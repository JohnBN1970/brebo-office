import type {
  AccountingLedgerAccount,
  AccountingProvider,
  AccountingTaxRate,
  AccountingPurchaseInvoice,
} from "./accounting-provider";
import { getPurchaseInvoice, listLedgerAccounts, listPurchaseInvoices, listTaxRates } from "./moneybird";

type MoneybirdAccountingEnv = Pick<Env, "MONEYBIRD_ADMINISTRATION_ID" | "MONEYBIRD_ACCESS_TOKEN">;

export class MoneybirdAccountingProvider implements AccountingProvider {
  readonly provider = "moneybird" as const;

  constructor(private readonly env: MoneybirdAccountingEnv) {}

  async listPurchaseInvoices(): Promise<AccountingPurchaseInvoice[]> {
    const invoices = await listPurchaseInvoices(this.env as Env);
    return invoices.map(invoice => this.normalize(invoice));
  }

  async getPurchaseInvoice(id: string): Promise<AccountingPurchaseInvoice> {
    return this.normalize(await getPurchaseInvoice(this.env as Env, id));
  }

  private normalize(invoice: Awaited<ReturnType<typeof getPurchaseInvoice>>): AccountingPurchaseInvoice {
    return {
      provider_document_id: invoice.id,
      provider_contact_id: invoice.contact_id,
      supplier_name: invoice.supplier_name,
      reference: invoice.reference,
      date: invoice.date,
      due_date: invoice.due_date,
      entry_number: invoice.entry_number,
      state: invoice.state,
      currency: invoice.currency,
      exchange_rate: invoice.exchange_rate,
      prices_are_incl_tax: invoice.prices_are_incl_tax,
      tax_number: invoice.tax_number,
      totals: {
        net: invoice.total_price_excl_tax,
        net_base: invoice.total_price_excl_tax_base,
        gross: invoice.total_price_incl_tax,
        gross_base: invoice.total_price_incl_tax_base,
        paid: invoice.paid_amount,
      },
      created_at: invoice.created_at,
      updated_at: invoice.updated_at,
      lines: invoice.details.map(detail => ({
        provider_line_id: detail.id,
        description: detail.description,
        quantity: detail.amount_decimal ?? detail.amount,
        unit_price: detail.price,
        net_amount: detail.total_price_excl_tax_with_discount,
        tax_rate_id: detail.tax_rate_id,
        ledger_account_id: detail.ledger_account_id,
        project_id: detail.project_id,
        product_id: detail.product_id,
        period: detail.period,
        row_order: detail.row_order,
        tax_report_reference: detail.tax_report_reference,
        is_optional: detail.is_optional,
        is_selected: detail.is_selected,
      })),
      fiscal_allocations: invoice.fiscal_allocations.map(allocation => ({
        provider_allocation_id: allocation.id,
        ledger_account_id: allocation.ledger_account_id,
        private_ledger_account_id: allocation.private_ledger_account_id,
        percentage: allocation.percentage,
        price: allocation.price,
        price_base: allocation.price_base,
      })),
      payments: invoice.payments.map(payment => ({
        provider_payment_id: payment.id,
        amount: payment.price,
        date: payment.payment_date,
        financial_mutation_id: payment.financial_mutation_id,
        financial_account_id: payment.financial_account_id,
        transaction_identifier: payment.transaction_identifier,
        linked_payment_id: payment.linked_payment_id,
      })),
      attachments: invoice.attachments.map(attachment => ({
        provider_attachment_id: attachment.id,
        filename: attachment.filename,
        content_type: attachment.content_type,
        size: attachment.size,
      })),
    };
  }

  async listTaxRates(): Promise<AccountingTaxRate[]> {
    const rates = await listTaxRates(this.env as Env);
    return rates.map(rate => ({
      provider_tax_rate_id: rate.id, name: rate.name, percentage: rate.percentage,
      tax_rate_type: rate.tax_rate_type, show_tax: rate.show_tax, active: rate.active, country: rate.country,
    }));
  }

  async listLedgerAccounts(): Promise<AccountingLedgerAccount[]> {
    const accounts = await listLedgerAccounts(this.env as Env);
    return accounts.map(account => ({
      provider_account_id: account.id,
      name: account.name,
      account_type: account.account_type,
      account_code: account.account_id,
      parent_provider_account_id: account.parent_id,
      active: account.active,
      allowed_document_types: account.allowed_document_types,
      taxonomy: account.taxonomy_item ? {
        version: account.taxonomy_item.taxonomy_version, code: account.taxonomy_item.code,
        name: account.taxonomy_item.name, english_name: account.taxonomy_item.name_english,
        reference: account.taxonomy_item.reference,
      } : null,
      financial_account_id: account.financial_account_id,
      created_at: account.created_at,
      updated_at: account.updated_at,
    }));
  }
}
