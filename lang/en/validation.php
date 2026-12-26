<?php

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — Validation Strings (English)
//
//  Deliberately thin: Laravel's own English messages are already
//  good, and restating them here would only create two copies to
//  keep in step. What this file exists for is the `attributes`
//  block below.
//
//  Without it, Laravel names a field by its database column — "The
//  company_name field is required", "The holder_id field is
//  required" — which reads like a developer error rather than an
//  instruction. Everything absent from this file falls through to
//  the framework's own wording, which is what we want.
//
//  Keep this list in step with lang/ar/validation.php's attributes.
//  ValidationLanguageTest checks that they match.
// ══════════════════════════════════════════════════════════════════

return [

    // Laravel has no built-in message for "at least one capital
    // letter" (see App\Rules\ContainsUppercaseLetter), so this one
    // line is ours. The other password messages (letters, numbers,
    // symbols) still come from the framework.
    'password' => [
        'uppercase' => 'The password must contain at least one capital letter (e.g. A).',
    ],

    // Inventory purchase quantities — see App\Rules\HalfStepQuantity.
    'half_step_qty' => 'Quantity must be a whole or half number (e.g. 1, 1.5, 2, 2.5).',

    // Sales Invoice with no customer — see StoreSaleRequest::messages().
    'sale_customer_required' => 'Please choose a customer for this Sales Invoice. (For a sale with no customer, use Cash Sales.)',

    // Sales date — see StoreSaleRequest::messages().
    'sale_date_not_future' => 'A sale can be recorded for today or any past date. Future dates are not allowed.',

    'attributes' => [
        'name'                  => 'name',
        'company_name'          => 'company name',
        'email'                 => 'email',
        'password'              => 'password',
        'password_confirmation' => 'password confirmation',
        'current_password'      => 'current password',
        'currency'              => 'currency',
        'language'              => 'language',
        'code'                  => 'verification code',
        'date'                  => 'date',
        'due_date'              => 'due date',
        'given_at'              => 'date handed out',
        'settlement_date'       => 'settlement date',
        'mobile'                => 'mobile number',
        'message'               => 'message',
        'type'                  => 'type',
        'transfer_type'         => 'transfer type',
        'amount'                => 'amount',
        'amount_now'            => 'amount paid now',
        'qty'                   => 'quantity',
        'useful_life_years'     => 'useful life',
        'qty_produced'          => 'quantity produced',
        'unit_price'            => 'unit price',
        'labor_cost'            => 'labour cost',
        'customer_id'           => 'customer',
        'vendor_id'             => 'supplier',
        'category_id'           => 'category',
        'item_id'               => 'item',
        'holder_id'             => 'custody holder',
        'method'                => 'payment method',
        'vat_rate'              => 'VAT rate',
        'business_types'        => 'business type',

        // Form fields added in the labels sweep (see ValidationLabelsTest).
        'admin_email'                            => 'administrator e-mail',
        'admin_name'                             => 'administrator name',
        'admin_password'                         => 'administrator password',
        'bank_amount'                            => 'bank balance',
        'cash_amount'                            => 'cash box balance',
        'base_unit_name'                         => 'base unit',
        'business_types.*'                       => 'business type',
        'category'                               => 'category',
        'count'                                  => 'number of repeats',
        'customers'                              => 'customers',
        'customers.*.amount'                     => 'customer balance',
        'customers.*.customer_id'                => 'customer',
        'direction'                              => 'direction',
        'due_in_days'                            => 'days until due',
        'equipment'                              => 'equipment',
        'equipment.*.accumulated_depreciation'   => 'accumulated depreciation',
        'equipment.*.amount'                     => 'equipment cost',
        'equipment.*.category_id'                => 'equipment category',
        'equipment.*.date'                       => 'purchase date',
        'equipment.*.name'                       => 'equipment name',
        'file'                                   => 'file',
        'frequency'                              => 'repeat frequency',
        'installment_count'                      => 'number of instalments',
        'installment_interval_days'              => 'days between instalments',
        'inventory'                              => 'opening stock',
        'inventory.*.item_id'                    => 'item',
        'inventory.*.qty'                        => 'quantity',
        'inventory.*.unit_price'                 => 'unit cost',
        'is_production_labor'                    => 'production labor',
        'kind'                                   => 'category kind',
        'lines'                                  => 'lines',
        'lines.*.amount'                         => 'amount',
        'lines.*.base_unit_name'                 => 'base unit',
        'lines.*.category_id'                    => 'category',
        'lines.*.description'                    => 'description',
        'lines.*.item_id'                        => 'item',
        'lines.*.purchase_line_id'               => 'purchase line',
        'lines.*.qty'                            => 'quantity',
        'lines.*.qty_per_uom'                    => 'units inside',
        'lines.*.sale_line_id'                   => 'sale line',
        'lines.*.unit_price'                     => 'unit price',
        'lines.*.uom'                            => 'unit',
        'lines.*.vat_rate'                       => 'VAT rate',
        'lines.*.withholding_rate'               => 'withholding tax rate',
        'materials'                              => 'raw materials',
        'materials.*.item_id'                    => 'raw material',
        'materials.*.qty'                        => 'material quantity',
        'mode'                                   => 'payment mode',
        'name_ar'                                => 'Arabic name',
        'note'                                   => 'note',
        'opening_date'                           => 'opening date',
        'owner_id'                               => 'owner',
        'payment_channel_id'                     => 'payment account',
        'phone'                                  => 'phone number',
        'qty_per_uom'                            => 'units inside',
        'refund_method'                          => 'refund method',
        'sale_id'                                => 'invoice',
        'sale_kind'                              => 'sale type',
        'sales_channel_id'                       => 'sales channel',
        'suppliers'                              => 'suppliers',
        'suppliers.*.amount'                     => 'supplier balance',
        'suppliers.*.vendor_id'                  => 'supplier',
        'trial_ends_at'                          => 'trial end date',
        'uom'                                    => 'unit',
    ],

];
