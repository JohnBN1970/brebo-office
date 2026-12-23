export interface AccountingPurchaseInvoiceLine {
  provider_line_id: string;
  description: string | null;
  quantity: string | null;
  unit_price: string | null;
  net_amount: string | null;
  tax_rate_id: string | null;
  ledger_account_id: string | null;
  project_id: string | null;
  product_id: string | null;
  period: string | null;
  row_order: number | null;
  tax_report_reference: Array<string | null>;
  is_optional: boolean | null;
  is_selected: boolean | null;
}

export interface AccountingPurchaseInvoice {
  provider_document_id: string;
  provider_contact_id: string | null;
  supplier_name: string | null;
  reference: string | null;
  date: string | null;
  due_date: string | null;
  entry_number: number | null;
  state: string;
  currency: string;
  exchange_rate: string | null;
  prices_are_incl_tax: boolean | null;
  tax_number: string | null;
  totals: {
    net: string | null;
    net_base: string | null;
    gross: string | null;
    gross_base: string | null;
    paid: string;
  };
  created_at: string | null;
  updated_at: string | null;
  lines: AccountingPurchaseInvoiceLine[];
  fiscal_allocations: Array<{
    provider_allocation_id: string;
    ledger_account_id: string | null;
    private_ledger_account_id: string | null;
    percentage: string | null;
    price: string | null;
    price_base: string | null;
  }>;
  payments: Array<{
    provider_payment_id: string;
    amount: string;
    date: string | null;
    financial_mutation_id: string | null;
    financial_account_id: string | null;
    transaction_identifier: string | null;
    linked_payment_id: string | null;
  }>;
  attachments: Array<{
    provider_attachment_id: string;
    filename: string;
    content_type: string;
    size: number;
  }>;
}

export interface AccountingLedgerAccount {
  provider_account_id: string; name: string; account_type: string; account_code: string | null;
  parent_provider_account_id: string | null; active: boolean; allowed_document_types: string[];
  taxonomy: { version: string | null; code: string | null; name: string | null; english_name: string | null; reference: string | null; } | null;
  financial_account_id: string | null; created_at: string | null; updated_at: string | null;
}
export interface AccountingTaxRate {
  provider_tax_rate_id: string; name: string; percentage: string | null; tax_rate_type: string;
  show_tax: boolean | null; active: boolean | null; country: string | null;
}

/**
 * Provider-neutral read contract for the bookkeeping system.
 * This boundary exposes classified accounting facts; it never creates or pays them.
 */
export interface AccountingProvider {
  readonly provider: string;
  listPurchaseInvoices(): Promise<AccountingPurchaseInvoice[]>;
  listLedgerAccounts(): Promise<AccountingLedgerAccount[]>;
  listTaxRates(): Promise<AccountingTaxRate[]>;
}
