import { sha256Hex } from "./crypto";
export class MoneybirdResponseError extends Error {
  constructor(readonly status: number, message = "Moneybird request failed.") { super(message); this.name = "MoneybirdResponseError"; }
}
export interface SalesInvoiceDispatch { idempotency_key: string; sales_invoice: Record<string, unknown>; sending?: Record<string, unknown>; expected?: { net_cents: string; gross_cents: string }; }
export interface MoneybirdSalesInvoiceResult { id: string; invoice_id: string | null; state: string; invoice_date: string | null; due_date: string | null; sent_at: string | null; contact_id?: string | null; workflow_id?: string | null; document_style_id?: string | null; identity_id?: string | null; }
export interface MoneybirdSalesInvoiceReceivableResult extends MoneybirdSalesInvoiceResult { contact_id: string | null; currency: string; total_price_excl_tax: string | null; total_price_incl_tax: string | null; paid_amount: string; version: string | number | null; }
export interface MoneybirdConnectionResult { administration_id: string; administration_name: string | null; }
export interface MoneybirdSupplierContactResult { id:string|null; company_name:string|null; firstname:string|null; lastname:string|null; address1:string|null; address2:string|null; zipcode:string|null; city:string|null; country:string|null; phone:string|null; email:string|null; customer_id:string|null; tax_number:string|null; chamber_of_commerce:string|null; bank_account:string|null; delivery_method:string|null; direct_debit:boolean; sepa_active:boolean; sepa_iban:string|null; sepa_iban_account_name:string|null; sepa_bic:string|null; sepa_mandate_id:string|null; sepa_mandate_date:string|null; sepa_sequence_type:string|null; }
export interface MoneybirdPurchasePaymentResult { id:string; price:string; payment_date:string|null; financial_account_id:string|null; financial_mutation_id:string|null; payment_transaction_id:string|null; transaction_identifier:string|null; linked_payment_id:string|null; }
export interface MoneybirdPurchaseInvoiceDetailResult {
  id: string; tax_rate_id: string | null; ledger_account_id: string | null; project_id: string | null; product_id: string | null;
  amount: string | null; amount_decimal: string | null; description: string | null; price: string | null; period: string | null;
  row_order: number | null; total_price_excl_tax_with_discount: string | null; total_price_excl_tax_with_discount_base: string | null;
  tax_report_reference: Array<string | null>; mandatory_tax_text: string | null; is_optional: boolean | null; is_selected: boolean | null;
  created_at: string | null; updated_at: string | null;
}
export interface MoneybirdFiscalAllocationResult {
  id: string; ledger_account_id: string | null; private_ledger_account_id: string | null; percentage: string | null;
  price: string | null; price_base: string | null; created_at: string | null; updated_at: string | null;
}
export interface MoneybirdPurchaseInvoiceAttachmentResult { id: string; filename: string; content_type: string; size: number; }
export interface MoneybirdPurchaseInvoiceResult {
  id: string; contact_id: string | null; supplier_name: string | null; supplier_contact: MoneybirdSupplierContactResult | null;
  reference: string | null; date: string | null; due_date: string | null; entry_number: number | null; state: string;
  currency: string; exchange_rate: string | null; revenue_invoice: boolean | null; prices_are_incl_tax: boolean | null; tax_number: string | null;
  total_price_excl_tax: string | null; total_price_excl_tax_base: string | null;
  total_price_incl_tax: string | null; total_price_incl_tax_base: string | null; paid_amount: string; paid_at: string | null;
  created_at: string | null; updated_at: string | null; payments: MoneybirdPurchasePaymentResult[];
  details: MoneybirdPurchaseInvoiceDetailResult[]; fiscal_allocations: MoneybirdFiscalAllocationResult[];
  attachments: MoneybirdPurchaseInvoiceAttachmentResult[]; version: string | number | null; origin: string | null;
}
export interface MoneybirdLedgerAmount { ledger_account_id:string; ledger_account_name:string|null; account_type:string|null; value:string; }
export interface MoneybirdLedgerTaxonomyItemResult {
  taxonomy_version: string | null; code: string | null; name: string | null; name_english: string | null; reference: string | null;
}
export interface MoneybirdLedgerAccountResult {
  id: string; name: string; account_type: string; account_id: string | null; parent_id: string | null;
  active: boolean; allowed_document_types: string[]; taxonomy_item: MoneybirdLedgerTaxonomyItemResult | null;
  financial_account_id: string | null; created_at: string | null; updated_at: string | null;
}
export interface MoneybirdTaxRateResult {
  id: string; name: string; percentage: string | null; tax_rate_type: string;
  show_tax: boolean | null; active: boolean | null; country: string | null;
  created_at: string | null; updated_at: string | null;
}
export interface MoneybirdBusinessHealthResult { period:string; profit_loss:{total_revenue:string;gross_profit:string;operating_profit:string;net_profit:string;total_expenses:string;revenue_by_ledger_account:MoneybirdLedgerAmount[];direct_costs_by_ledger_account:MoneybirdLedgerAmount[];expenses_by_ledger_account:MoneybirdLedgerAmount[];other_income_expenses_by_ledger_account:MoneybirdLedgerAmount[];}; bank:{opening_balance:string;closing_balance:string;accounts:Array<{id:string;name:string;identifier:string;type:string;currency:string;opening_balance:string;closing_balance:string}>;}; }
export async function checkMoneybirdConnection(env: Env): Promise<MoneybirdConnectionResult> { const administrationId=env.MONEYBIRD_ADMINISTRATION_ID; const response=await moneybirdFetch("https://moneybird.com/api/v2/administrations.json",env,{method:"GET"}); const value:unknown=await response.json(); if(!Array.isArray(value)) throw new MoneybirdResponseError(502,"Invalid Moneybird response."); const administration=value.find(candidate=>!!candidate&&typeof candidate==="object"&&String((candidate as Record<string,unknown>).id??"")===administrationId); if(!administration||typeof administration!=="object") throw new MoneybirdResponseError(404,"Configured Moneybird administration is not accessible."); return {administration_id:administrationId,administration_name:typeof (administration as Record<string,unknown>).name==="string"?(administration as Record<string,unknown>).name as string:null}; }
export async function getPurchaseInvoice(env: Env, id: string): Promise<MoneybirdPurchaseInvoiceResult> {
  if (!/^\d+$/.test(id)) throw new MoneybirdResponseError(422);
  const base = `https://moneybird.com/api/v2/${encodeURIComponent(env.MONEYBIRD_ADMINISTRATION_ID)}`;
  const response = await moneybirdFetch(`${base}/documents/purchase_invoices/${id}.json`, env, { method: "GET", signal: AbortSignal.timeout(10000) });
  const result = purchaseInvoiceResult(await response.json());
  if (result.id !== id) throw new MoneybirdResponseError(502, "Unexpected purchase invoice identity.");
  return result;
}
export async function listPurchaseInvoices(env: Env): Promise<MoneybirdPurchaseInvoiceResult[]> { const base=`https://moneybird.com/api/v2/${encodeURIComponent(env.MONEYBIRD_ADMINISTRATION_ID)}`, result:MoneybirdPurchaseInvoiceResult[]=[]; const perPage=100; for(let page=1;page<=100;page++){const response=await moneybirdFetch(`${base}/documents/purchase_invoices.json?per_page=${perPage}&page=${page}&filter=${encodeURIComponent("period:this_year,state:all")}`,env,{method:"GET"}); const value:unknown=await response.json(); if(!Array.isArray(value)) throw new MoneybirdResponseError(502,"Invalid Moneybird purchase invoice response."); for(const candidate of value) result.push(purchaseInvoiceResult(candidate)); if(value.length<perPage) break;} return result; }
export async function listLedgerAccounts(env: Env): Promise<MoneybirdLedgerAccountResult[]> {
  const base = `https://moneybird.com/api/v2/${encodeURIComponent(env.MONEYBIRD_ADMINISTRATION_ID)}`;
  const response = await moneybirdFetch(`${base}/ledger_accounts.json`, env, { method: "GET", signal: AbortSignal.timeout(10000) });
  const raw: unknown = await response.json();
  if (!Array.isArray(raw)) throw new MoneybirdResponseError(502, "Invalid Moneybird ledger account response.");
  return raw.map(candidate => {
    if (!candidate || typeof candidate !== "object" || Array.isArray(candidate)) throw new MoneybirdResponseError(502, "Invalid Moneybird ledger account response.");
    const row = candidate as Record<string, unknown>;
    const id = String(row.id ?? "");
    const name = stringValue(row.name) ?? "";
    const accountType = stringValue(row.account_type) ?? "";
    if (!/^\d+$/.test(id) || !name || !accountType) throw new MoneybirdResponseError(502, "Invalid Moneybird ledger account response.");
    const taxonomyRaw = row.taxonomy_item && typeof row.taxonomy_item === "object" && !Array.isArray(row.taxonomy_item)
      ? row.taxonomy_item as Record<string, unknown> : null;
    return {
      id, name, account_type: accountType, account_id: stringValue(row.account_id),
      parent_id: stringValue(row.parent_id), active: typeof row.active === "boolean" ? row.active : row.archived !== true,
      allowed_document_types: Array.isArray(row.allowed_document_types)
        ? row.allowed_document_types.filter((entry): entry is string => typeof entry === "string") : [],
      taxonomy_item: taxonomyRaw ? {
        taxonomy_version: stringValue(taxonomyRaw.taxonomy_version), code: stringValue(taxonomyRaw.code),
        name: stringValue(taxonomyRaw.name), name_english: stringValue(taxonomyRaw.name_english),
        reference: stringValue(taxonomyRaw.reference),
      } : null,
      financial_account_id: stringValue(row.financial_account_id),
      created_at: stringValue(row.created_at), updated_at: stringValue(row.updated_at),
    };
  });
}
export async function listTaxRates(env: Env): Promise<MoneybirdTaxRateResult[]> {
  const base = `https://moneybird.com/api/v2/${encodeURIComponent(env.MONEYBIRD_ADMINISTRATION_ID)}`;
  const result: MoneybirdTaxRateResult[] = [];
  for (let page = 1; page <= 100; page++) {
    const response = await moneybirdFetch(`${base}/tax_rates.json?per_page=100&page=${page}`, env, {
      method: "GET", signal: AbortSignal.timeout(10000),
    });
    const raw: unknown = await response.json();
    if (!Array.isArray(raw)) throw new MoneybirdResponseError(502, "Invalid Moneybird tax rate response.");
    const rows = raw.map(candidate => {
      if (!candidate || typeof candidate !== "object" || Array.isArray(candidate)) throw new MoneybirdResponseError(502, "Invalid Moneybird tax rate response.");
      const row = candidate as Record<string, unknown>;
      const id = String(row.id ?? "");
      const name = stringValue(row.name) ?? "";
      const percentage = row.percentage === null ? null : stringValue(row.percentage) ?? "";
      const taxRateType = stringValue(row.tax_rate_type) ?? "";
      if (!/^\d+$/.test(id) || !name || (percentage !== null && !/^-?\d+(?:\.\d+)?$/.test(percentage)) || !taxRateType) {
        throw new MoneybirdResponseError(502, "Invalid Moneybird tax rate response.");
      }
      return {
        id, name, percentage, tax_rate_type: taxRateType,
        show_tax: typeof row.show_tax === "boolean" ? row.show_tax : null,
        active: typeof row.active === "boolean" ? row.active : null,
        country: stringValue(row.country), created_at: stringValue(row.created_at), updated_at: stringValue(row.updated_at),
      };
    });
    result.push(...rows);
    if (rows.length < 100) break;
  }
  return result;
}
export async function listSalesInvoices(env: Env): Promise<MoneybirdSalesInvoiceReceivableResult[]> { const base=`https://moneybird.com/api/v2/${encodeURIComponent(env.MONEYBIRD_ADMINISTRATION_ID)}`; const byId=new Map<string,MoneybirdSalesInvoiceReceivableResult>(); await collectSalesInvoices(base,"period:this_year,state:all",env,byId); await collectSalesInvoices(base,"state:open",env,byId); return Array.from(byId.values()); }
export async function getBusinessHealth(env:Env):Promise<MoneybirdBusinessHealthResult>{ const base=`https://moneybird.com/api/v2/${encodeURIComponent(env.MONEYBIRD_ADMINISTRATION_ID)}`; const [profitLossRaw,ledgerAccountsRaw,financialAccountsRaw,aggregateCashRaw]=await Promise.all([moneybirdJson(`${base}/reports/profit_loss.json?period=this_year`,env),moneybirdJson(`${base}/ledger_accounts.json`,env),moneybirdJson(`${base}/financial_accounts.json`,env),moneybirdJson(`${base}/reports/cash_flow.json?period=this_month`,env)]); if(!profitLossRaw||typeof profitLossRaw!=="object"||Array.isArray(profitLossRaw))throw new MoneybirdResponseError(502,"Invalid Moneybird profit-loss response."); if(!Array.isArray(ledgerAccountsRaw)||!Array.isArray(financialAccountsRaw))throw new MoneybirdResponseError(502,"Invalid Moneybird account response."); if(!aggregateCashRaw||typeof aggregateCashRaw!=="object"||Array.isArray(aggregateCashRaw))throw new MoneybirdResponseError(502,"Invalid Moneybird cash-flow response."); const ledgerNames=new Map<string,{name:string|null;account_type:string|null}>(); for(const candidate of ledgerAccountsRaw){if(!candidate||typeof candidate!=="object")continue;const row=candidate as Record<string,unknown>;const id=stringValue(row.id);if(!id)continue;ledgerNames.set(id,{name:stringValue(row.name),account_type:stringValue(row.account_type)});} const profitLoss=profitLossRaw as Record<string,unknown>,aggregateCash=aggregateCashRaw as Record<string,unknown>; const bankAccounts=financialAccountsRaw.filter((candidate):candidate is Record<string,unknown>=>!!candidate&&typeof candidate==="object"&&!Array.isArray(candidate)&&String((candidate as Record<string,unknown>).type??"").includes("BankAccount")); const accounts=await Promise.all(bankAccounts.map(async(account)=>{const id=String(account.id??"");let cash:Record<string,unknown>={};if(id){const raw=await moneybirdJson(`${base}/reports/cash_flow.json?period=this_month&financial_account_id=${encodeURIComponent(id)}`,env);if(raw&&typeof raw==="object"&&!Array.isArray(raw))cash=raw as Record<string,unknown>;}return{id,name:stringValue(account.name)??"Bankrekening",identifier:stringValue(account.identifier)??"",type:stringValue(account.type)??"BankAccount",currency:stringValue(account.currency)??"EUR",opening_balance:numberString(cash.opening_balance),closing_balance:numberString(cash.closing_balance)};})); return{period:"this_year",profit_loss:{total_revenue:numberString(profitLoss.total_revenue),gross_profit:numberString(profitLoss.gross_profit),operating_profit:numberString(profitLoss.operating_profit),net_profit:numberString(profitLoss.net_profit),total_expenses:numberString(profitLoss.total_expenses),revenue_by_ledger_account:ledgerAmounts(profitLoss.revenue_by_ledger_account,ledgerNames),direct_costs_by_ledger_account:ledgerAmounts(profitLoss.direct_costs_by_ledger_account,ledgerNames),expenses_by_ledger_account:ledgerAmounts(profitLoss.expenses_by_ledger_account,ledgerNames),other_income_expenses_by_ledger_account:ledgerAmounts(profitLoss.other_income_expenses_by_ledger_account,ledgerNames)},bank:{opening_balance:numberString(aggregateCash.opening_balance),closing_balance:numberString(aggregateCash.closing_balance),accounts}}; }
async function collectSalesInvoices(base:string,filter:string,env:Env,byId:Map<string,MoneybirdSalesInvoiceReceivableResult>):Promise<void>{const perPage=100;for(let page=1;page<=100;page++){const response=await moneybirdFetch(`${base}/sales_invoices.json?per_page=${perPage}&page=${page}&filter=${encodeURIComponent(filter)}`,env,{method:"GET"});const value:unknown=await response.json();if(!Array.isArray(value))throw new MoneybirdResponseError(502,"Invalid Moneybird sales invoice response.");for(const candidate of value){const invoice=salesInvoiceReceivableResult(candidate);byId.set(invoice.id,invoice);}if(value.length<perPage)break;}}
/** Office creates an exact draft, verifies it, and only then requests sending. */
export async function createAndSendSalesInvoice(command: SalesInvoiceDispatch, env: Env): Promise<MoneybirdSalesInvoiceResult> {
  const base = `https://moneybird.com/api/v2/${encodeURIComponent(env.MONEYBIRD_ADMINISTRATION_ID)}`;
  const contactId = command.sales_invoice.contact_id;
  if (typeof contactId !== "string" || !/^\d+$/.test(contactId)) throw new MoneybirdResponseError(422, "Invalid sales contact.");
  // Existing legacy callers retain their contract. Native Office commands must bind exact totals.
  if (command.idempotency_key.startsWith("office-sales-invoice-") && !command.expected)
    throw new MoneybirdResponseError(422, "Missing Office invoice totals.");
  if (command.expected && (typeof command.expected.net_cents !== "string" || typeof command.expected.gross_cents !== "string"
      || !/^\d{1,12}$/.test(command.expected.net_cents) || !/^\d{1,12}$/.test(command.expected.gross_cents)
      || BigInt(command.expected.net_cents) > BigInt(command.expected.gross_cents)))
    throw new MoneybirdResponseError(422, "Invalid expected invoice totals.");
  const createKey = await sha256Hex("sales-invoice:create:" + command.idempotency_key);
  const sendKey = await sha256Hex("sales-invoice:send:" + command.idempotency_key);
  const created = await moneybirdFetch(`${base}/sales_invoices.json`, env, {
    method: "POST", signal: AbortSignal.timeout(10000),
    headers: { "Content-Type": "application/json", "Idempotency-Key": createKey },
    body: JSON.stringify({ sales_invoice: command.sales_invoice }),
  });
  const createdRaw: unknown = await created.json();
  const draft = invoiceResult(createdRaw);
  if (!/^\d+$/.test(draft.id) || draft.state !== "draft" || draft.invoice_id !== null || draft.contact_id !== contactId)
    throw new MoneybirdResponseError(502, "Unverified Moneybird draft.");
  verifyOfficeInvoice(command, createdRaw);
  const sent = await moneybirdFetch(`${base}/sales_invoices/${encodeURIComponent(draft.id)}/send_invoice.json`, env, {
    method: "PATCH", signal: AbortSignal.timeout(10000),
    headers: { "Content-Type": "application/json", "Idempotency-Key": sendKey },
    body: JSON.stringify({ sales_invoice_sending: command.sending ?? {} }),
  });
  const sentRaw: unknown = await sent.json();
  const result = invoiceResult(sentRaw);
  if (result.id !== draft.id || result.contact_id !== contactId || !result.invoice_id || !result.sent_at
      || !["open", "late", "reminded", "pending_payment"].includes(result.state))
    throw new MoneybirdResponseError(502, "Unverified Moneybird send result.");
  verifyOfficeInvoice(command, sentRaw);
  return result;
}

function centsEqual(raw: unknown, expected: string): boolean {
  if (typeof raw !== "string" || !/^\d{1,12}(?:\.\d{1,4})?$/.test(raw)) return false;
  const [whole, fraction = ""] = raw.split(".");
  const units = BigInt(whole!) * 10000n + BigInt(fraction.padEnd(4, "0"));
  return units === BigInt(expected) * 100n;
}

function verifyOfficeInvoice(command: SalesInvoiceDispatch, raw: unknown): void {
  if (!command.expected) return;
  const row = raw as Record<string, unknown>;
  if (!centsEqual(row.total_price_excl_tax, command.expected.net_cents)
    || !centsEqual(row.total_price_incl_tax, command.expected.gross_cents)
    || row.currency !== command.sales_invoice.currency
    || row.reference !== command.sales_invoice.reference
    || row.invoice_date !== command.sales_invoice.invoice_date
    || row.due_date !== command.sales_invoice.due_date
    || row.prices_are_incl_tax !== command.sales_invoice.prices_are_incl_tax)
    throw new MoneybirdResponseError(502, "Moneybird invoice differs from reviewed Office invoice.");
}
export async function moneybirdFetch(url:string,env:Pick<Env, "MONEYBIRD_ACCESS_TOKEN">,init:RequestInit):Promise<Response>{const response=await fetch(url,{...init,redirect:"manual",headers:{...init.headers,Authorization:`Bearer ${env.MONEYBIRD_ACCESS_TOKEN}`,Accept:"application/json"}});if(!response.ok)throw new MoneybirdResponseError(response.status);return response;}
async function moneybirdJson(url:string,env:Env):Promise<unknown>{const response=await moneybirdFetch(url,env,{method:"GET"});return response.json();}
function ledgerAmounts(value:unknown,names:Map<string,{name:string|null;account_type:string|null}>):MoneybirdLedgerAmount[]{if(!value||typeof value!=="object"||Array.isArray(value))return[];const rows=(value as Record<string,unknown>).ledger_accounts;if(!Array.isArray(rows))return[];const result:MoneybirdLedgerAmount[]=[];for(const candidate of rows){if(!candidate||typeof candidate!=="object")continue;const row=candidate as Record<string,unknown>;const id=String(row.ledger_account_id??"");if(!id)continue;const meta=names.get(id);result.push({ledger_account_id:id,ledger_account_name:meta?.name??null,account_type:meta?.account_type??null,value:numberString(row.value)});}return result;}
function numberString(value:unknown):string{const number=Number(value??0);return Number.isFinite(number)?number.toFixed(4):"0.0000";}
function purchaseInvoiceResult(value:unknown):MoneybirdPurchaseInvoiceResult {
  if (!value || typeof value !== "object" || Array.isArray(value)) throw new MoneybirdResponseError(502, "Invalid Moneybird purchase invoice response.");
  const invoice = value as Record<string, unknown>;
  if (invoice.id === undefined || invoice.id === null) throw new MoneybirdResponseError(502, "Invalid Moneybird purchase invoice response.");
  const contact = invoice.contact && typeof invoice.contact === "object" && !Array.isArray(invoice.contact)
    ? invoice.contact as Record<string, unknown> : null;
  const company = stringValue(contact?.company_name)?.trim() ?? "";
  const firstname = stringValue(contact?.firstname)?.trim() ?? "";
  const lastname = stringValue(contact?.lastname)?.trim() ?? "";
  const person = [firstname, lastname].filter(Boolean).join(" ").trim();
  const paymentsRaw = Array.isArray(invoice.payments) ? invoice.payments : [];
  const payments: MoneybirdPurchasePaymentResult[] = [];
  let paid = 0;
  for (const candidate of paymentsRaw) {
    if (!candidate || typeof candidate !== "object" || Array.isArray(candidate)) continue;
    const payment = candidate as Record<string, unknown>;
    const price = numberString(payment.price ?? 0);
    const amount = Number(price);
    if (Number.isFinite(amount)) paid += Math.abs(amount);
    payments.push({
      id: String(payment.id ?? ""), price, payment_date: stringValue(payment.payment_date),
      financial_account_id: stringValue(payment.financial_account_id), financial_mutation_id: stringValue(payment.financial_mutation_id),
      payment_transaction_id: stringValue(payment.payment_transaction_id), transaction_identifier: stringValue(payment.transaction_identifier),
      linked_payment_id: stringValue(payment.linked_payment_id),
    });
  }
  const detailsRaw = Array.isArray(invoice.details) ? invoice.details : [];
  const details: MoneybirdPurchaseInvoiceDetailResult[] = detailsRaw.map(candidate => {
    if (!candidate || typeof candidate !== "object" || Array.isArray(candidate)) throw new MoneybirdResponseError(502, "Invalid Moneybird purchase invoice detail response.");
    const detail = candidate as Record<string, unknown>;
    const id = String(detail.id ?? "");
    const rowOrder = detail.row_order === undefined || detail.row_order === null ? null : Number(detail.row_order);
    if (!/^\d+$/.test(id) || (rowOrder !== null && (!Number.isInteger(rowOrder) || rowOrder < 0))) throw new MoneybirdResponseError(502, "Invalid Moneybird purchase invoice detail response.");
    return {
      id, tax_rate_id: stringValue(detail.tax_rate_id), ledger_account_id: stringValue(detail.ledger_account_id),
      project_id: stringValue(detail.project_id), product_id: stringValue(detail.product_id),
      amount: stringValue(detail.amount), amount_decimal: stringValue(detail.amount_decimal),
      description: stringValue(detail.description), price: stringValue(detail.price), period: stringValue(detail.period),
      row_order: rowOrder, total_price_excl_tax_with_discount: stringValue(detail.total_price_excl_tax_with_discount),
      total_price_excl_tax_with_discount_base: stringValue(detail.total_price_excl_tax_with_discount_base),
      tax_report_reference: Array.isArray(detail.tax_report_reference) ? detail.tax_report_reference.map(entry => typeof entry === "string" ? entry : null) : [],
      mandatory_tax_text: stringValue(detail.mandatory_tax_text),
      is_optional: typeof detail.is_optional === "boolean" ? detail.is_optional : null,
      is_selected: typeof detail.is_selected === "boolean" ? detail.is_selected : null,
      created_at: stringValue(detail.created_at), updated_at: stringValue(detail.updated_at),
    };
  });
  const fiscalRaw = Array.isArray(invoice.fiscal_allocations) ? invoice.fiscal_allocations : [];
  const fiscalAllocations: MoneybirdFiscalAllocationResult[] = fiscalRaw.map(candidate => {
    if (!candidate || typeof candidate !== "object" || Array.isArray(candidate)) throw new MoneybirdResponseError(502, "Invalid Moneybird fiscal allocation response.");
    const allocation = candidate as Record<string, unknown>;
    const id = String(allocation.id ?? "");
    if (!/^\d+$/.test(id)) throw new MoneybirdResponseError(502, "Invalid Moneybird fiscal allocation response.");
    return {
      id, ledger_account_id: stringValue(allocation.ledger_account_id), private_ledger_account_id: stringValue(allocation.private_ledger_account_id),
      percentage: stringValue(allocation.percentage), price: stringValue(allocation.price), price_base: stringValue(allocation.price_base),
      created_at: stringValue(allocation.created_at), updated_at: stringValue(allocation.updated_at),
    };
  });
  const attachmentsRaw = Array.isArray(invoice.attachments) ? invoice.attachments : [];
  const attachments: MoneybirdPurchaseInvoiceAttachmentResult[] = attachmentsRaw.map(candidate => {
    if (!candidate || typeof candidate !== "object" || Array.isArray(candidate)) throw new MoneybirdResponseError(502, "Invalid Moneybird purchase invoice attachment response.");
    const attachment = candidate as Record<string, unknown>;
    const id = String(attachment.id ?? "");
    const filename = stringValue(attachment.filename) ?? "";
    const contentType = stringValue(attachment.content_type) ?? "";
    const size = Number(attachment.size);
    if (!/^\d+$/.test(id) || !filename || !contentType || !Number.isSafeInteger(size) || size < 0) throw new MoneybirdResponseError(502, "Invalid Moneybird purchase invoice attachment response.");
    return { id, filename, content_type: contentType, size };
  });
  const entryNumber = invoice.entry_number === undefined || invoice.entry_number === null ? null : Number.isInteger(Number(invoice.entry_number)) ? Number(invoice.entry_number) : null;
  return {
    id: String(invoice.id), contact_id: invoice.contact_id === undefined || invoice.contact_id === null ? null : String(invoice.contact_id),
    supplier_name: company || person || null, supplier_contact: contact ? supplierContactResult(contact) : null,
    reference: stringValue(invoice.reference), date: stringValue(invoice.date), due_date: stringValue(invoice.due_date),
    entry_number: entryNumber, state: stringValue(invoice.state) ?? "unknown", currency: stringValue(invoice.currency) ?? "EUR",
    exchange_rate: stringValue(invoice.exchange_rate), revenue_invoice: typeof invoice.revenue_invoice === "boolean" ? invoice.revenue_invoice : null,
    prices_are_incl_tax: typeof invoice.prices_are_incl_tax === "boolean" ? invoice.prices_are_incl_tax : null,
    tax_number: stringValue(invoice.tax_number), total_price_excl_tax: stringValue(invoice.total_price_excl_tax),
    total_price_excl_tax_base: stringValue(invoice.total_price_excl_tax_base), total_price_incl_tax: stringValue(invoice.total_price_incl_tax),
    total_price_incl_tax_base: stringValue(invoice.total_price_incl_tax_base), paid_amount: paid.toFixed(4),
    paid_at: stringValue(invoice.paid_at), created_at: stringValue(invoice.created_at), updated_at: stringValue(invoice.updated_at),
    payments, details, fiscal_allocations: fiscalAllocations, attachments,
    version: typeof invoice.version === "string" || typeof invoice.version === "number" ? invoice.version : null,
    origin: stringValue(invoice.origin),
  };
}
function salesInvoiceReceivableResult(value:unknown):MoneybirdSalesInvoiceReceivableResult{if(!value||typeof value!=="object")throw new MoneybirdResponseError(502,"Invalid Moneybird sales invoice response.");const invoice=value as Record<string,unknown>;if(invoice.id===undefined||invoice.id===null)throw new MoneybirdResponseError(502,"Invalid Moneybird sales invoice response.");const payments=Array.isArray(invoice.payments)?invoice.payments:[];let paid=0;for(const candidate of payments){if(!candidate||typeof candidate!=="object")continue;const payment=candidate as Record<string,unknown>,amount=Number(payment.price??payment.amount??0);if(Number.isFinite(amount)&&amount>0)paid+=amount;}return{id:String(invoice.id),invoice_id:stringValue(invoice.invoice_id),state:stringValue(invoice.state)??"unknown",invoice_date:stringValue(invoice.invoice_date),due_date:stringValue(invoice.due_date),sent_at:stringValue(invoice.sent_at),contact_id:invoice.contact_id===undefined||invoice.contact_id===null?null:String(invoice.contact_id),currency:stringValue(invoice.currency)??"EUR",total_price_excl_tax:stringValue(invoice.total_price_excl_tax),total_price_incl_tax:stringValue(invoice.total_price_incl_tax),paid_amount:paid.toFixed(4),version:typeof invoice.version==="string"||typeof invoice.version==="number"?invoice.version:null};}
function supplierContactResult(contact:Record<string,unknown>):MoneybirdSupplierContactResult{return{id:contact.id===undefined||contact.id===null?null:String(contact.id),company_name:stringValue(contact.company_name),firstname:stringValue(contact.firstname),lastname:stringValue(contact.lastname),address1:stringValue(contact.address1),address2:stringValue(contact.address2),zipcode:stringValue(contact.zipcode),city:stringValue(contact.city),country:stringValue(contact.country),phone:stringValue(contact.phone),email:stringValue(contact.email),customer_id:stringValue(contact.customer_id),tax_number:stringValue(contact.tax_number),chamber_of_commerce:stringValue(contact.chamber_of_commerce),bank_account:stringValue(contact.bank_account),delivery_method:stringValue(contact.delivery_method),direct_debit:contact.direct_debit===true,sepa_active:contact.sepa_active===true,sepa_iban:stringValue(contact.sepa_iban),sepa_iban_account_name:stringValue(contact.sepa_iban_account_name),sepa_bic:stringValue(contact.sepa_bic),sepa_mandate_id:stringValue(contact.sepa_mandate_id),sepa_mandate_date:stringValue(contact.sepa_mandate_date),sepa_sequence_type:stringValue(contact.sepa_sequence_type)};}
function stringValue(value:unknown):string|null{return typeof value==="string"&&value.trim()!==""?value.trim():value!==undefined&&value!==null?String(value).trim()||null:null;}
function invoiceResult(value: unknown): MoneybirdSalesInvoiceResult {
  if (!value || typeof value !== "object" || Array.isArray(value)) throw new MoneybirdResponseError(502, "Invalid Moneybird response.");
  const invoice = value as Record<string, unknown>;
  if (typeof invoice.id !== "string") throw new MoneybirdResponseError(502, "Invalid Moneybird response.");
  const providerId = (value: unknown) => typeof value === "string" && /^\d+$/.test(value) ? value : null;
  return { id: invoice.id, invoice_id: typeof invoice.invoice_id === "string" ? invoice.invoice_id : null,
    state: typeof invoice.state === "string" ? invoice.state : "unknown",
    invoice_date: typeof invoice.invoice_date === "string" ? invoice.invoice_date : null,
    due_date: typeof invoice.due_date === "string" ? invoice.due_date : null,
    sent_at: typeof invoice.sent_at === "string" ? invoice.sent_at : null,
    contact_id: providerId(invoice.contact_id), workflow_id: providerId(invoice.workflow_id),
    document_style_id: providerId(invoice.document_style_id), identity_id: providerId(invoice.identity_id) };
}