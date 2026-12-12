<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\AccountHead;
use App\Models\AccountHistory;
use App\Models\Customer;
use App\Models\CustomerLedger;
use App\Models\ExpenseVoucher;
use App\Models\JournalEntry;
use App\Models\PaymentVoucher;
use App\Models\Purchase;
use App\Models\ReceiptsVoucher;
use App\Models\Sale;
use App\Models\Vendor;
use App\Models\VoucherMaster;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;

class AccountsHeadController extends Controller
{
    public function index()
    {
        $heads = AccountHead::all();

        // Exclude system control accounts (AR, AP, SALES, PURCHASE, DISCOUNT, TAX)
        $excludedCodes = ['AR', 'AP', 'SALES', 'PURCHASE', 'GEN-EXP', 'DISC-EXP', 'DISC-INC', 'TAX-REC', 'WHT-PAY'];
        $excludedTitles = [
            'Accounts Receivable',
            'Accounts Payable',
            'Sales Revenue',
            'Purchase Expense',
            'General Expense',
            'Discount Allowed',
            'Discount Received',
            'Advance Income Tax / WHT Deducted',
            'Withholding Tax Payable'
        ];

        $accounts = Account::with(['head', 'histories.user'])
            ->whereNotIn('account_code', $excludedCodes)
            ->whereNotIn('title', $excludedTitles)
            ->orderBy('id', 'asc')
            ->get();

        return view('admin_panel.chart_of_accounts', compact('heads', 'accounts'));
    }

    public function storeHead(Request $request)
    {
        $request->validate([
            'name' => 'required|unique:account_heads,name',
        ]);

        AccountHead::create([
            'name' => $request->name,
        ]);

        return back()->with('success', 'Account Head added successfully!');
    }

    public function storeAccount(Request $request)
    {
        $request->validate([
            'head_id' => 'required|exists:account_heads,id',
            'title' => 'required',
            'opening_balance' => 'required|numeric',
            'type' => 'required',
        ]);

        $initialBalance = (float) $request->opening_balance;

        $account = Account::create([
            'head_id' => $request->head_id,
            'title' => $request->title,
            'opening_balance' => $initialBalance,
            'current_balance' => $initialBalance, // Sync current balance initially
            'type' => $request->type,
            'status' => $request->has('status') ? 1 : 0,
        ]);

        $account->account_code = 'ACC-'.str_pad($account->id, 4, '0', STR_PAD_LEFT);
        $account->save();

        // Log initial balance history
        AccountHistory::create([
            'account_id' => $account->id,
            'old_balance' => 0,
            'new_balance' => $initialBalance,
            'user_id' => auth()->id(),
            'user_name' => auth()->user()->name ?? 'User',
            'note' => 'Account created with initial balance: Rs ' . number_format($initialBalance, 2),
        ]);

        return back()->with('success', 'Account added successfully!');
    }

    public function updateAccount(Request $request, $id)
    {
        $request->validate([
            'head_id' => 'required|exists:account_heads,id',
            'title' => 'required',
            'opening_balance' => 'required|numeric',
            'current_balance' => 'required|numeric',
            'type' => 'required',
        ]);

        $account = Account::findOrFail($id);

        $oldOpening = (float) $account->opening_balance;
        $newOpening = (float) $request->opening_balance;

        $oldCurrent = (float) $account->current_balance;
        $newCurrent = (float) $request->current_balance;

        $account->title = $request->title;
        $account->head_id = $request->head_id;
        $account->type = $request->type;
        $account->opening_balance = $newOpening;
        $account->current_balance = $newCurrent;
        $account->status = $request->has('status') ? 1 : 0;

        $account->save();

        // Create detailed audit log entry if opening balance, current balance changed or note provided
        if ($oldOpening != $newOpening || $oldCurrent != $newCurrent || $request->filled('note')) {
            $user = auth()->user();

            $noteParts = [];
            if ($oldCurrent != $newCurrent) {
                $diff = $newCurrent - $oldCurrent;
                $diffStr = ($diff >= 0 ? '+' : '') . number_format($diff, 2);
                $noteParts[] = "Current Balance: Rs " . number_format($oldCurrent, 2) . " -> Rs " . number_format($newCurrent, 2) . " (Diff: " . $diffStr . ")";
            }
            if ($oldOpening != $newOpening) {
                $noteParts[] = "Opening: Rs " . number_format($oldOpening, 2) . " -> Rs " . number_format($newOpening, 2);
            }
            if ($request->filled('note')) {
                $noteParts[] = "Reason: " . $request->note;
            }

            AccountHistory::create([
                'account_id' => $account->id,
                'old_balance' => $oldCurrent,
                'new_balance' => $newCurrent,
                'user_id' => $user ? $user->id : null,
                'user_name' => $user ? $user->name : 'User',
                'note' => implode(' | ', $noteParts),
            ]);
        }

        return back()->with('success', 'Account "' . $account->title . '" ledger balance updated successfully!');
    }

    public function showLedger($id, Request $request)
    {
        $account = Account::findOrFail($id);

        $query = JournalEntry::where('account_id', $id)
            ->orderBy('entry_date', 'asc')
            ->orderBy('id', 'asc');

        if ($request->filled('from_date') && $request->filled('to_date')) {
            $query->whereBetween('entry_date', [$request->from_date, $request->to_date]);
        }

        $entries = $query->get();

        // Prefetch party/source models safely. Laravel's normal morph eager loading
        // throws when old rows contain an alias or a deleted model class, which is
        // exactly the kind of data that also hides party names.
        $this->prefetchMorphRelations($entries);

        // Resolve party + document link for every row. Cash/Bank side entries often do
        // not store the party on the journal entry itself, so we fall back to the
        // source voucher/sale/purchase to display the party name.
        $entries->each(function (JournalEntry $entry) {
            $party = $this->resolveEntryParty($entry);

            $entry->display_party_name = $party['name'] ?? null;
            $entry->display_party_type = $party['type'] ?? null;
            $entry->display_party_badge = $party['badge'] ?? 'bg-secondary';
            $entry->display_voucher_no = $this->resolveVoucherNo($entry);

            [$entry->document_url, $entry->document_label] = $this->resolveDocumentLink($entry);
        });

        return view('admin_panel.accounts.ledger', compact('account', 'entries'));
    }

    /**
     * Safely eager-load polymorphic relations without blowing up on invalid types.
     */
    private function prefetchMorphRelations($entries): void
    {
        $this->prefetchMorph($entries, 'party', 'party_type', 'party_id');
        $this->prefetchMorph($entries, 'source', 'source_type', 'source_id');
    }

    private function prefetchMorph($entries, string $relation, string $typeColumn, string $idColumn): void
    {
        $groups = [];

        foreach ($entries as $entry) {
            $type = $entry->{$typeColumn};
            $id = $entry->{$idColumn};

            if ($type && $id) {
                $groups[$type][] = $id;
            } else {
                $entry->setRelation($relation, null);
            }
        }

        foreach ($groups as $type => $ids) {
            $class = Relation::getMorphedModel($type) ?: $type;

            if (! is_string($class) || ! class_exists($class)) {
                foreach ($entries as $entry) {
                    if ($entry->{$typeColumn} === $type) {
                        $entry->setRelation($relation, null);
                    }
                }

                continue;
            }

            try {
                $models = $class::whereIn('id', array_unique($ids))->get()->keyBy('id');
            } catch (\Throwable $e) {
                $models = collect();
            }

            foreach ($entries as $entry) {
                if ($entry->{$typeColumn} === $type) {
                    $entry->setRelation($relation, $models->get($entry->{$idColumn}));
                }
            }
        }
    }

    /**
     * Resolve the party for a journal entry.
     *
     * The party is normally stored on the journal entry, but for the cash/bank side
     * of receipts and payments it is intentionally left empty (to avoid double
     * counting in customer/vendor balances). In that case we read the party from
     * the source document instead.
     */
    private function resolveEntryParty(JournalEntry $entry): array
    {
        $party = null;
        $source = null;

        // Invalid / aliased morph types can throw, so never let a bad old row
        // break the whole ledger page.
        try {
            $party = $entry->party;
        } catch (\Throwable $e) {
            $party = null;
        }

        try {
            $source = $entry->source;
        } catch (\Throwable $e) {
            $source = null;
        }

        // Fallback for entries whose party_type is an alias or an old class name.
        if (! $party && $entry->party_id && is_numeric($entry->party_id)) {
            $entryPartyType = strtolower((string) $entry->party_type);

            if (str_contains($entryPartyType, 'customer')) {
                $party = Customer::find($entry->party_id);
            } elseif (str_contains($entryPartyType, 'vendor')) {
                $party = Vendor::find($entry->party_id);
            } elseif (str_contains($entryPartyType, 'account')) {
                $party = Account::find($entry->party_id);
            }
        }

        if (! $party && $source) {
            try {
                if (method_exists($source, 'party')) {
                    $party = $source->party;
                }

                if (! $party && method_exists($source, 'customer_relation')) {
                    $party = $source->customer_relation;
                }

                if (! $party && method_exists($source, 'customer')) {
                    $party = $source->customer;
                }

                if (! $party && method_exists($source, 'vendor')) {
                    $party = $source->vendor;
                }

                // Generic fallback for legacy source models (ReceiptsVoucher,
                // PaymentVoucher, ExpenseVoucher, etc.) which store a party as
                // a plain id/type instead of a polymorphic relation.
                if (! $party) {
                    $party = $this->resolvePartyFromAttributes($source);
                }
            } catch (\Throwable $e) {
                $party = null;
            }
        }

        // Last resorts for V2 vouchers whose party was never saved.
        if (! $party && $source instanceof VoucherMaster) {
            $party = $this->resolvePartyFromVoucherInvoice($source, $entry)
                ?? $this->resolvePartyFromCustomerLedger($source);
        }

        if (! $party) {
            return [];
        }

        if ($party instanceof Customer) {
            return [
                'name' => $party->customer_name ?? $party->name ?? 'Customer',
                'type' => 'Customer',
                'badge' => 'bg-primary',
            ];
        }

        if ($party instanceof Vendor) {
            return [
                'name' => $party->name ?? $party->title ?? 'Vendor',
                'type' => 'Vendor',
                'badge' => 'bg-warning text-dark',
            ];
        }

        if ($party instanceof Account) {
            return [
                'name' => $party->title ?? 'Account',
                'type' => 'Account',
                'badge' => 'bg-info text-dark',
            ];
        }

        // Fallback for any other party model
        $name = $party->customer_name ?? $party->name ?? $party->title ?? null;

        return $name ? [
            'name' => $name,
            'type' => class_basename($party),
            'badge' => 'bg-secondary',
        ] : [];
    }

    /**
     * Resolve a party from plain attributes used by legacy voucher tables.
     */
    private function resolvePartyFromAttributes($source)
    {
        $partyId = $source->party_id ?? null;
        $rawPartyType = $source->party_type ?? $source->type ?? '';
        $partyType = is_string($rawPartyType) ? strtolower($rawPartyType) : '';

        if ($partyId && is_numeric($partyId)) {
            if (str_contains($partyType, 'vendor')) {
                return Vendor::find($partyId);
            }

            if (str_contains($partyType, 'customer') || str_contains($partyType, 'walkin')) {
                return Customer::find($partyId);
            }

            if (str_contains($partyType, 'account')) {
                return Account::find($partyId);
            }
        }

        if (! empty($source->customer_id)) {
            return Customer::find($source->customer_id);
        }

        if (! empty($source->vendor_id)) {
            return Vendor::find($source->vendor_id);
        }

        return null;
    }

    /**
     * Try to identify the party from the invoice/bill referenced by a voucher.
     */
    private function resolvePartyFromVoucherInvoice(VoucherMaster $voucher, JournalEntry $entry)
    {
        if (! in_array($voucher->voucher_type, [VoucherMaster::TYPE_RECEIPT, VoucherMaster::TYPE_PAYMENT, VoucherMaster::TYPE_JOURNAL], true)) {
            return null;
        }

        $candidates = $this->getInvoiceCandidates($voucher, $entry);

        if (empty($candidates)) {
            return null;
        }

        $sales = $this->findSalesByInvoiceNumbers($candidates, $voucher->voucher_type !== VoucherMaster::TYPE_PAYMENT);
        $purchases = $this->findPurchasesByInvoiceNumbers($candidates, $voucher->voucher_type !== VoucherMaster::TYPE_RECEIPT);

        if (($sales->count() + $purchases->count()) !== 1) {
            return null;
        }

        if ($sales->count() === 1) {
            return $sales->first()->customer_relation;
        }

        return $purchases->first()->vendor;
    }

    /**
     * Last resort: match the voucher number in the customer ledger description.
     */
    private function resolvePartyFromCustomerLedger(VoucherMaster $voucher)
    {
        if (empty($voucher->voucher_no)) {
            return null;
        }

        $ledger = CustomerLedger::where('description', 'like', '%'.$voucher->voucher_no.'%')
            ->latest('id')
            ->first();

        return $ledger ? $ledger->customer : null;
    }

    /**
     * Get all invoice/bill numbers mentioned in a voucher.
     */
    private function getInvoiceCandidates(VoucherMaster $voucher, JournalEntry $entry): array
    {
        $voucher->loadMissing('details');

        $textParts = [$entry->description, $voucher->remarks];
        foreach ($voucher->details as $detail) {
            $textParts[] = $detail->narration;
        }

        $text = implode(' ', array_filter($textParts));

        // Matches invoice/bill numbers like INV-0002, INV0002, INV-2026-0001, BILL-12, etc.
        preg_match_all('/\b([A-Z]{2,6}[-\/]?\d+(?:[-\/]\d+)*)\b/i', $text, $matches);

        return array_values(array_unique(array_map('strtoupper', $matches[1] ?? [])));
    }

    private function findSalesByInvoiceNumbers(array $candidates, bool $search)
    {
        if (! $search || empty($candidates)) {
            return collect();
        }

        return Sale::where(function ($q) use ($candidates) {
            foreach ($candidates as $candidate) {
                $q->orWhereRaw('UPPER(invoice_no) = ?', [$candidate]);
            }
        })->get();
    }

    private function findPurchasesByInvoiceNumbers(array $candidates, bool $search)
    {
        if (! $search || empty($candidates)) {
            return collect();
        }

        return Purchase::where(function ($q) use ($candidates) {
            foreach ($candidates as $candidate) {
                $q->orWhereRaw('UPPER(invoice_no) = ?', [$candidate]);
            }
        })->get();
    }

    /**
     * Safely read the voucher/invoice number from the source document.
     */
    private function resolveVoucherNo(JournalEntry $entry): string
    {
        try {
            $source = $entry->source;

            if (! $source) {
                return '-';
            }

            foreach (['voucher_no', 'invoice_no', 'pvid', 'rvid'] as $field) {
                if (! empty($source->{$field})) {
                    return (string) $source->{$field};
                }
            }
        } catch (\Throwable $e) {
            return '-';
        }

        return '-';
    }

    /**
     * Find a link to the document (invoice / voucher) that created this entry.
     */
    private function resolveDocumentLink(JournalEntry $entry): array
    {
        try {
            $source = $entry->source;
        } catch (\Throwable $e) {
            $source = null;
        }

        if (! $source) {
            return [null, null];
        }

        if ($source instanceof Sale) {
            return [route('sales.invoice', $source->id), 'View Sale Invoice'];
        }

        if ($source instanceof Purchase) {
            return [route('purchase.invoice', $source->id), 'View Purchase Bill'];
        }

        if ($source instanceof ReceiptsVoucher) {
            return [route('print', $source->id), 'View Receipt Voucher'];
        }

        if ($source instanceof PaymentVoucher) {
            return [route('Paymentprint', $source->id), 'View Payment Voucher'];
        }

        if ($source instanceof VoucherMaster) {
            // Try to link directly to the invoice/bill mentioned in the voucher.
            $invoiceLink = $this->resolveVoucherInvoiceLink($source, $entry);
            if ($invoiceLink) {
                return $invoiceLink;
            }

            switch ($source->voucher_type) {
                case VoucherMaster::TYPE_RECEIPT:
                    return [route('print', $source->id), 'View Receipt Voucher'];
                case VoucherMaster::TYPE_PAYMENT:
                    return [route('Paymentprint', $source->id), 'View Payment Voucher'];
                case VoucherMaster::TYPE_JOURNAL:
                case VoucherMaster::TYPE_CONTRA:
                    return [route('journalprint', $source->id), 'View Journal Voucher'];
            }

            return [null, null];
        }

        if ($source instanceof ExpenseVoucher) {
            return [route('expenseprint', $source->id), 'View Expense Voucher'];
        }

        return [null, null];
    }

    /**
     * Extract an invoice/bill number from the voucher narration and resolve its link.
     */
    private function resolveVoucherInvoiceLink(VoucherMaster $voucher, JournalEntry $entry): ?array
    {
        if (! in_array($voucher->voucher_type, [VoucherMaster::TYPE_RECEIPT, VoucherMaster::TYPE_PAYMENT, VoucherMaster::TYPE_JOURNAL], true)) {
            return null;
        }

        $candidates = $this->getInvoiceCandidates($voucher, $entry);

        if (empty($candidates)) {
            return null;
        }

        $sales = $this->findSalesByInvoiceNumbers($candidates, $voucher->voucher_type !== VoucherMaster::TYPE_PAYMENT);
        $purchases = $this->findPurchasesByInvoiceNumbers($candidates, $voucher->voucher_type !== VoucherMaster::TYPE_RECEIPT);

        // Only link directly when a single document is involved. If multiple
        // invoices were settled, the voucher print page shows the full breakdown.
        if (($sales->count() + $purchases->count()) !== 1) {
            return null;
        }

        if ($sales->count() === 1) {
            return [route('sales.invoice', $sales->first()->id), 'View Sale Invoice'];
        }

        return [route('purchase.invoice', $purchases->first()->id), 'View Purchase Bill'];
    }

    public function toggleStatus($id)
    {
        $account = Account::findOrFail($id);
        $account->status = ! $account->status;
        $account->save();

        return back()->with('success', 'Account status updated successfully!');
    }
}
