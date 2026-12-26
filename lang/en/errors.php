<?php

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — Error Strings (English)
//
//  Referenced from the auth middleware and LoginRequest. These are
//  shown directly to the user, so they explain what happened and
//  what to do next rather than just naming the failure.
// ══════════════════════════════════════════════════════════════════

return [

    // Shown when an individual user account has been switched off by
    // a company admin (App\Http\Controllers\App\UserController).
    'account_suspended' => 'This account has been deactivated. Please contact your company administrator.',

    // An account whose company no longer exists. It cannot be let in:
    // a null company_id switches the tenant scope off rather than
    // narrowing it — see User::accessDenialReason().
    'account_orphaned' => 'This account is no longer linked to a company. Please contact support.',

    // Shown when the whole company has been switched off by a super
    // admin, or its subscription period has ended.
    'company_suspended' => 'Your company account is not active. Please contact support to reactivate it.',

    // Shown when the subscription window has lapsed — distinct from
    // a manual deactivation so the user knows renewal is the fix.
    'subscription_expired' => 'Your subscription has ended. Please renew to regain access to your account.',

    // Shown when a receipt/payment would settle more than the
    // invoice or bill it is pointed at still owes — see
    // App\Http\Requests\Concerns\GuardsPaymentAmount.
    'payment_exceeds_balance' => 'This is more than the remaining balance of :remaining. Reduce the amount — or, for a customer who paid more, tick "Keep the extra for this customer".',

    // Shown when a document's lines add up past what any money
    // column can hold — see GuardsDocumentTotal.
    'total_too_large' => 'The total of these lines is larger than the maximum of :max.',

    // Shown when "paid now" on a partial exceeds the document.
    'paid_now_exceeds_total' => 'Paid now cannot be more than the total of :total.',

    // Shown when the same form is submitted twice in quick
    // succession — see App\Http\Middleware\PreventDuplicateSubmission.
    'duplicate_submission' => 'That looks like the same entry you just saved, so it was not recorded again. Check the list below. If you really meant to enter it twice, try again in a moment.',

    // Stock can never end a day below zero — see
    // App\Services\StockTimeline and the GuardsStockLevels /
    // GuardsRawMaterialStock checks.
    //
    // Not enough on the document's own date:
    'insufficient_stock' => 'Only :available :unit of ":item" were in stock on :date. Record the purchase first (dated on or before :date), or check the date and quantity.',
    // Enough on the day, but a later sale or production run would
    // then be left without stock:
    'stock_needed_later' => 'This would leave ":item" short by :short :unit on :date, because that stock is needed by a later sale or production run. Record the purchase first, or check the date and quantity.',
    // Editing/deleting a purchase or production run, or resetting
    // opening stock, would take away stock that was already sold:
    'stock_already_used' => 'Not allowed: some of ":item" was already sold or used, so stock would be short by :short :unit on :date. Change or delete those sales or production runs first.',

    // Shown when a destructive action is attempted by an employee
    // — deleting a record is a company-admin action.
    'delete_requires_admin' => 'Only a company administrator can delete a financial record.',

    // Role/tenant mismatch — a member reaching an admin route, or a
    // user with no company reaching the app area.
    'forbidden' => 'You do not have permission to access this page.',


    'custody_already_settled' => 'This custody has already been settled, so it was not settled again. To change the settlement, delete the custody and record it again.',
    'opening_balance_not_a_bill' => 'Opening stock and equipment were already owned when you started using the app — there is nothing to pay for them. If you still owe a supplier, enter that under Opening Balance → Suppliers.',
    'ob_accumulated_depreciation_too_high' => 'Depreciation already taken cannot be more than what the equipment cost.',
    'ob_window_closed' => 'The opening balance could be entered or corrected until :date, six months after the company was created. It can no longer be changed.',
    'ob_not_posted' => 'Save the opening balance first, then correct its lines.',
    'ob_line_has_payments' => 'Payments were already recorded on this balance, so it cannot be removed. Correct the amount instead, or first remove those payments under "Payments on this record" in the Edit window of this line.',
    'ob_line_has_payments_party' => 'Payments were already recorded on this balance under this name, so the customer or supplier cannot be changed. Correct the amount, or first remove those payments under "Payments on this record" in the Edit window of this line.',
    'ob_already_posted' => 'The opening balance was already saved from another tab. What you typed here was not saved. The saved figures are shown now, and you can correct any line with Edit.',
    'ob_supplier_below_paid' => 'You already paid this supplier :paid of this balance. The balance cannot be less than that.',
    'ob_date_after_first_activity' => 'The opening date must be :date or earlier. That is the first day something was recorded in the app.',
    'opening_balance_edit_there' => 'This is part of the opening balance. Correct it in Settings > Opening Balance.',
    'credit_needs_invoice' => 'Customer credit can only be used to pay one of that customer\'s invoices.',
    'credit_not_enough' => 'This customer only has :available of credit available.',
    'credit_payment_not_editable' => 'A payment made from customer credit cannot be edited into a cash payment. Remove it and record the payment again.',
    'credit_already_used' => ':used of this customer credit has already been used to pay invoices, so it cannot be removed or reduced below that. Remove those invoice payments first.',

    // Audit fixes, round 3 (M1, M2, M5, M8).
    'supplier_payment_needs_bill' => 'To pay a supplier, choose the bill you are paying. A payment with no bill behind it would make the supplier\'s statement disagree with your books. For a purchase paid on the spot, record it as a Cash Expense instead.',
    'invalid_report_date' => 'One of the report dates was not a valid date, so it was ignored and the usual period is shown instead.',
    'report_range_reversed' => 'The "From" date was after the "To" date, so the two were swapped.',
    'sale_line_needs_item' => 'Pick the item being sold on this line. A line with no item skips the stock check and records no cost, which would make this sale look like pure profit.',
    'payment_managed_elsewhere' => [
        'opening_balance' => 'This payment is your starting cash or bank balance. Change it on the Opening Balance screen, not here.',
        'custody' => 'This payment is part of an employee custody. Change it on the Custody screen, not here.',
        'owner' => 'This payment is part of an owner\'s capital or withdrawal. Change it on the Owners screen, not here.',
        'other' => 'This payment was created by another screen and cannot be changed here.',
    ],
    // Low finding 11.
    'item_unit_change_needs_confirm' => 'This item has already been bought or sold, so changing its units per pack must be confirmed. Records already entered keep their old conversion; only new ones use the new figure.',

    // A name that is already used in the SAME company — see
    // App\Rules\UniqueNameInCompany. Spaces at the start/end and
    // capital letters do not make a name different.
    'duplicate_customer' => 'A customer named ":name" already exists. Add something to tell them apart, e.g. a city or a number.',
    'duplicate_vendor'   => 'A supplier or employee named ":name" already exists. Add something to tell them apart, e.g. a city or a number.',
    'duplicate_employee' => 'A team member named ":name" already exists. Add something to tell them apart, e.g. a second name or a number.',

    // ── Quantity returns (sales return / purchase return) ─────────
    'return_nothing'            => 'Enter the quantity returned on at least one line.',
    'return_more_than_sold'     => 'You cannot return more of ":item" than was sold and not yet returned.',
    'return_more_than_bought'   => 'You cannot return more of ":item" than was bought and not yet returned.',
    'return_refund_method_needed' => 'The customer or supplier had already paid for these goods, so :amount must be given back. Choose how: cash, bank, or kept as credit.',
    'installment_due_date_needed' => 'This record is paid in installments, so the due date cannot be empty.',
    'installment_due_date_after_next' => 'The due date cannot be later than the next installment, which is due on :date.',
    'return_opening_balance'    => 'Opening balances cannot have returns. Correct the opening balance instead.',
    'return_before_original'     => 'The return date cannot be earlier than the date of the original sale or purchase.',
    'sale_has_returns'          => 'This sale has returns recorded against it, so it can no longer be edited or deleted. Delete its returns first if it was entered wrongly.',
    'purchase_has_returns'      => 'This purchase has returns recorded against it, so it can no longer be edited or deleted. Delete its returns first if it was entered wrongly.',

    // ── Payment dates, recurring expenses and the cash box ──────────
    'payment_before_document'   => 'The payment date cannot be earlier than the invoice date (:date).',
    'document_after_payment'    => 'A payment is recorded on this invoice on :date, so the invoice date cannot be later than that.',
    'expense_not_due_yet'       => 'This expense falls due on :date, so it cannot be paid yet.',
    'cash_not_enough'           => 'There is not enough money in the cash box: it would be below zero on :date. The most you can pay from the cash box on that date is :available.',
    'cash_not_enough_empty'     => 'Nothing can be paid from the cash box on :date, because its balance is zero or below on that day or later.',
    'cash_not_enough_edit'      => 'This cannot be saved because the cash box would be below zero on :date.',
    'cash_not_enough_sale_edit' => 'This cannot be saved because the cash box would be below zero on :date. If the money was handed back to the customer today, record it with "Apply quantity return" instead of editing the sale.',
    'cash_not_enough_delete'    => 'This cannot be deleted because the cash box would be below zero on :date.',
    'bank_not_enough'           => 'There is not enough money in the bank: it would be below zero on :date. The most you can pay from the bank on that date is :available.',
    'bank_not_enough_empty'     => 'Nothing can be paid from the bank on :date, because its balance is zero or below on that day or later.',
    'bank_not_enough_edit'      => 'This cannot be saved because the bank would be below zero on :date.',
    'bank_not_enough_sale_edit' => 'This cannot be saved because the bank would be below zero on :date. If the money was handed back to the customer today, record it with "Apply quantity return" instead of editing the sale.',
    'bank_not_enough_delete'    => 'This cannot be deleted because the bank would be below zero on :date.',
    'cash_ways'                 => 'To add money to the cash box, dated :date or earlier: record a customer collection in Receive / Pay, or money from a partner (Capital injection) in Owner Transactions (Owner injection / withdrawal). Or move money in from the bank or the wallet in Internal money transfer.',
    'cash_ways_opening'         => 'To add money to the cash box, dated :date or earlier: record a customer collection in Receive / Pay, or money from a partner (Capital injection) in Owner Transactions (Owner injection / withdrawal), or move money in from the bank or the wallet in Internal money transfer, or enter or correct the opening cash in Settings > Opening Balance.',
    'bank_ways'                 => 'To add money to the bank, dated :date or earlier: record a customer collection in Receive / Pay, or money from a partner (Capital injection) in Owner Transactions (Owner injection / withdrawal), paid by Bank, InstaPay or Visa. Or move money in from the cash box or the wallet in Internal money transfer.',
    'bank_ways_opening'         => 'To add money to the bank, dated :date or earlier: record a customer collection in Receive / Pay, or money from a partner (Capital injection) in Owner Transactions (Owner injection / withdrawal), paid by Bank, InstaPay or Visa. Or move money in from the cash box or the wallet in Internal money transfer, or enter or correct the opening bank balance in Settings > Opening Balance.',
    'wallet_not_enough'           => 'There is not enough money in the electronic wallet: it would be below zero on :date. The most you can pay from the wallet on that date is :available.',
    'wallet_not_enough_empty'     => 'Nothing can be paid from the electronic wallet on :date, because its balance is zero or below on that day or later.',
    'wallet_not_enough_edit'      => 'This cannot be saved because the electronic wallet would be below zero on :date.',
    'wallet_not_enough_sale_edit' => 'This cannot be saved because the electronic wallet would be below zero on :date. If the money was handed back to the customer today, record it with "Apply quantity return" instead of editing the sale.',
    'wallet_not_enough_delete'    => 'This cannot be deleted because the electronic wallet would be below zero on :date.',
    'wallet_ways'                 => 'To add money to the wallet, dated :date or earlier: record a customer collection in Receive / Pay, or money from a partner (Capital injection) in Owner Transactions (Owner injection / withdrawal), paid by Electronic Wallet. Or move money in from the cash box or the bank in Internal money transfer.',

    'transfer_place_cash'       => 'cash box (safe)',
    'transfer_place_bank'       => 'bank',
    'transfer_place_wallet'     => 'electronic wallet',
    'transfer_not_enough'       => 'There is not enough money in the :source for this transfer. The most you can transfer from it on :date is :available.',
    'transfer_delete_blocked'   => 'This transfer cannot be deleted because the :place would go below zero on :date or on a later day.',

    // ── Friendly error pages (resources/views/errors) ───────────────
    'back_home' => 'Back to Home',
    'page_403_title' => 'You do not have access to this page',
    'page_403_message' => 'Your role does not allow this. If you think it should, ask your company administrator.',
    'page_404_title' => 'This page does not exist',
    'page_404_message' => 'The address may be mistyped, or the page was moved or deleted. Nothing was changed.',
    'page_419_title' => 'This page has expired',
    'page_419_message' => 'You were away for a while. Open the home page and try again.',
    'page_429_title' => 'Too many attempts',
    'page_429_message' => 'Please wait a minute and try again.',
    'page_500_title' => 'Something went wrong on our side',
    'page_500_message' => 'It is not your fault. Please try again in a moment.',

    'already_deleted' => 'This item was already deleted, so there is nothing more to do. The page has been refreshed.',

    'labor_closeout_too_high' => 'You can close out at most :waiting, which is the labor estimate still waiting on that date.',
    'transfer_type_invalid'   => 'The selected transfer type is invalid.',
    'labor_settled_edit'      => 'This change cannot be saved. On :date, the labor paid in payroll or closed out would be :amount more than the estimate of the production runs. Keep the run\'s date and labor as they were, lower the production labor payroll, or ask a company admin to delete the close-out.',
    'labor_settled_delete'    => 'This production run cannot be deleted. On :date, the labor paid in payroll or closed out would be :amount more than the estimate of the production runs. Lower the production labor payroll, or ask a company admin to delete the close-out.',

];
