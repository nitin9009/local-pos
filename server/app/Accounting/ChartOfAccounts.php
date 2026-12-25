<?php

declare(strict_types=1);

namespace App\Accounting;

/**
 * The accounts every company starts with (ADR 0031): Tally's 28 groups,
 * which accountants know and the Tally export will use, and the built-in
 * accounts. Names are stored in English and shown in the reader's language
 * until the business renames them.
 *
 * A key is stored with its row and found by the posting rules: never
 * rename or remove one.
 */
final class ChartOfAccounts
{
    public const NATURES = ['asset', 'liability', 'income', 'expense'];

    /**
     * key => [name, parent key, nature, heading in the financial statements
     * (Schedule III, and ICAI's format for non-corporate entities), what it
     * holds in plain words]
     */
    public const GROUPS = [
        'fixed_assets' => ['Fixed Assets', null, 'asset', 'property_plant_equipment', 'Things the business keeps and uses'],
        'investments' => ['Investments', null, 'asset', 'investments', 'Money put into shares, funds or deposits'],
        'current_assets' => ['Current Assets', null, 'asset', 'other_current_assets', 'Money, stock and what others owe you'],
        'bank_accounts' => ['Bank Accounts', 'current_assets', 'asset', 'cash_and_bank', 'Your accounts with banks'],
        'cash_in_hand' => ['Cash-in-hand', 'current_assets', 'asset', 'cash_and_bank', 'Cash in the shop'],
        'deposits' => ['Deposits (Asset)', 'current_assets', 'asset', 'loans_and_advances', 'Deposits you have paid, such as for rent'],
        'loans_advances' => ['Loans & Advances (Asset)', 'current_assets', 'asset', 'loans_and_advances', 'Money you have lent or paid ahead'],
        'stock_in_hand' => ['Stock-in-hand', 'current_assets', 'asset', 'inventories', 'Goods you have to sell'],
        'sundry_debtors' => ['Sundry Debtors', 'current_assets', 'asset', 'trade_receivables', 'Customers who owe you'],
        'misc_expenses_asset' => ['Misc. Expenses (Asset)', null, 'asset', 'other_non_current_assets', 'Spending to be written off over years'],

        'capital_account' => ['Capital Account', null, 'liability', 'owners_funds', 'What the owners have put in'],
        'reserves_surplus' => ['Reserves & Surplus', 'capital_account', 'liability', 'reserves_and_surplus', 'Profit kept in the business'],
        'loans_liability' => ['Loans (Liability)', null, 'liability', 'borrowings', 'Money you have borrowed'],
        'bank_od' => ['Bank OD A/c', 'loans_liability', 'liability', 'borrowings', 'Bank overdrafts and cash credit'],
        'secured_loans' => ['Secured Loans', 'loans_liability', 'liability', 'borrowings', 'Loans against property or goods'],
        'unsecured_loans' => ['Unsecured Loans', 'loans_liability', 'liability', 'borrowings', 'Loans from family, friends and others'],
        // One loan account for each director of a company (ADR 0044 D2).
        'directors_loans' => ['Directors’ loan accounts', 'unsecured_loans', 'liability', 'borrowings', 'One loan account for each director'],
        'current_liabilities' => ['Current Liabilities', null, 'liability', 'other_current_liabilities', 'What you have to pay soon'],
        'duties_taxes' => ['Duties & Taxes', 'current_liabilities', 'liability', 'other_current_liabilities', 'GST and other taxes'],
        'provisions' => ['Provisions', 'current_liabilities', 'liability', 'provisions', 'Money set aside for coming bills'],
        'sundry_creditors' => ['Sundry Creditors', 'current_liabilities', 'liability', 'trade_payables', 'Suppliers you owe'],
        'branch_divisions' => ['Branch / Divisions', null, 'liability', 'other_current_liabilities', 'Amounts between your own branches'],
        'suspense' => ['Suspense A/c', null, 'liability', 'other_current_liabilities', 'Amounts still to be sorted out'],

        'sales_accounts' => ['Sales Accounts', null, 'income', 'revenue', 'What you sell'],
        'direct_incomes' => ['Direct Incomes', null, 'income', 'revenue', 'Other income from your main work'],
        'indirect_incomes' => ['Indirect Incomes', null, 'income', 'other_income', 'Income from anything else'],

        'purchase_accounts' => ['Purchase Accounts', null, 'expense', 'purchases', 'What you buy to sell'],
        'direct_expenses' => ['Direct Expenses', null, 'expense', 'other_expenses', 'Costs of getting goods to sell'],
        'indirect_expenses' => ['Indirect Expenses', null, 'expense', 'other_expenses', 'Costs of running the shop'],
    ];

    /** Groups whose accounts have a party on each line: no account is added by hand. */
    public const PARTY_GROUPS = ['sundry_debtors', 'sundry_creditors'];

    /**
     * Accounts the application posts to: key => [name, group key]. They can
     * be renamed, but not moved or archived. SGST is UTGST for a company in
     * a union territory that levies it.
     */
    public const REQUIRED = [
        'cash' => ['Cash', 'cash_in_hand'],
        'upi_clearing' => ['UPI awaiting settlement', 'current_assets'],
        'card_clearing' => ['Cards awaiting settlement', 'current_assets'],
        'customers' => ['Customers', 'sundry_debtors'],
        'suppliers' => ['Suppliers', 'sundry_creditors'],
        'stock' => ['Stock', 'stock_in_hand'],
        'sales' => ['Sales', 'sales_accounts'],
        'sales_returns' => ['Sales returns', 'sales_accounts'],
        'purchases' => ['Purchases', 'purchase_accounts'],
        'purchase_returns' => ['Purchase returns', 'purchase_accounts'],
        'round_off' => ['Round-off', 'indirect_expenses'],
        'opening_difference' => ['Difference in opening balances', 'suspense'],
        // Stock adjustments (ADR 0032): written off with a reason, or found.
        'stock_written_off' => ['Stock written off', 'indirect_expenses'],
        'stock_found' => ['Stock found', 'indirect_incomes'],
        // Stock written down to net realisable value, and written back (#121, AS 2 / Ind AS 2 paras 33–34).
        'stock_nrv_written_down' => ['Stock written down to net realisable value', 'direct_expenses'],
        // Posting a sale (ADR 0040): each sale's cost, and cess on what is sold.
        'cost_of_goods_sold' => ['Cost of goods sold', 'direct_expenses'],
        'output_cess' => ['Output cess', 'duties_taxes'],
        // An exchange (ADR 0041): the credit note's part set against the new
        // bill, and the part of the bill it pays. Nets to nil per exchange.
        'exchange_clearing' => ['Exchange adjustments', 'current_liabilities'],
        // A shift's cash counted short or over what was expected (ADR 0042).
        'cash_short_over' => ['Cash short or over', 'indirect_expenses'],
        // A company's cash taken out or put in by a director at a drawer (S7b-3b).
        'directors_loan' => ['Directors’ loan account', 'unsecured_loans'],
        'output_cgst' => ['Output CGST', 'duties_taxes'],
        'output_sgst' => ['Output SGST', 'duties_taxes'],
        'output_igst' => ['Output IGST', 'duties_taxes'],
        'input_cgst' => ['Input CGST', 'duties_taxes'],
        'input_sgst' => ['Input SGST', 'duties_taxes'],
        'input_igst' => ['Input IGST', 'duties_taxes'],
        'rcm_cgst_payable' => ['RCM CGST payable', 'duties_taxes'],
        'rcm_sgst_payable' => ['RCM SGST payable', 'duties_taxes'],
        'rcm_igst_payable' => ['RCM IGST payable', 'duties_taxes'],
        'rcm_cgst_pending' => ['RCM CGST credit not yet claimable', 'loans_advances'],
        'rcm_sgst_pending' => ['RCM SGST credit not yet claimable', 'loans_advances'],
        'rcm_igst_pending' => ['RCM IGST credit not yet claimable', 'loans_advances'],
        'gst_cash_ledger' => ['GST electronic cash ledger', 'loans_advances'],
    ];

    /** Accounts most shops need, the business's to change: key => [name, group key]. */
    public const STARTERS = [
        'capital' => ['Owner’s capital', 'capital_account'],
        'drawings' => ['Owner’s drawings', 'capital_account'],
        'furniture' => ['Furniture and fittings', 'fixed_assets'],
        'equipment' => ['Computers and equipment', 'fixed_assets'],
        'freight_inward' => ['Freight on purchases', 'direct_expenses'],
        'salaries' => ['Salaries and wages', 'indirect_expenses'],
        'rent' => ['Rent', 'indirect_expenses'],
        'electricity' => ['Electricity', 'indirect_expenses'],
        'phone_internet' => ['Phone and internet', 'indirect_expenses'],
        'advertising' => ['Advertising', 'indirect_expenses'],
        'repairs' => ['Repairs and maintenance', 'indirect_expenses'],
        'stationery' => ['Printing and stationery', 'indirect_expenses'],
        'travel' => ['Travel and conveyance', 'indirect_expenses'],
        'bank_charges' => ['Bank charges', 'indirect_expenses'],
        'payment_charges' => ['Card and UPI charges', 'indirect_expenses'],
        'discount_given' => ['Discount given', 'indirect_expenses'],
        'depreciation' => ['Depreciation', 'indirect_expenses'],
        'misc_expenses' => ['Other expenses', 'indirect_expenses'],
        'discount_received' => ['Discount received', 'indirect_incomes'],
        'interest_received' => ['Interest received', 'indirect_incomes'],
        'other_income' => ['Other income', 'indirect_incomes'],
    ];

    /** Names in a union territory that levies UTGST. */
    public const UTGST_NAMES = [
        'output_sgst' => 'Output UTGST',
        'input_sgst' => 'Input UTGST',
        'rcm_sgst_payable' => 'RCM UTGST payable',
        'rcm_sgst_pending' => 'RCM UTGST credit not yet claimable',
    ];

    /** @return array<string, array{string, string}> */
    public static function accounts(): array
    {
        return [...self::REQUIRED, ...self::STARTERS];
    }

    public static function isRequired(?string $systemKey): bool
    {
        return $systemKey !== null && isset(self::REQUIRED[$systemKey]);
    }

    /** A built-in group's name, in the reader's language. */
    public static function groupName(?string $systemKey, string $name): string
    {
        return $systemKey !== null && isset(self::GROUPS[$systemKey]) ? (string) __(self::GROUPS[$systemKey][0]) : $name;
    }

    /** What a built-in group holds, in plain words; null for the business's own. */
    public static function plainly(?string $systemKey): ?string
    {
        return $systemKey !== null && isset(self::GROUPS[$systemKey]) ? (string) __(self::GROUPS[$systemKey][4]) : null;
    }

    /**
     * A built-in account's name in the reader's language until the business
     * renames it. Never send it to a form that saves the name.
     */
    public static function accountName(?string $systemKey, string $name): string
    {
        if ($systemKey === null) {
            return $name;
        }

        $default = self::accounts()[$systemKey][0] ?? null;

        return $name === $default || $name === (self::UTGST_NAMES[$systemKey] ?? null) ? (string) __($name) : $name;
    }
}
