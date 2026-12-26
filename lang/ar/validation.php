<?php

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — Validation Strings (Arabic)
//
//  Without this file EVERY validation failure in the application
//  falls back to Laravel's English defaults — so an Arabic customer
//  filling an Arabic form is told "The password field must be at
//  least 8 characters." That was reported to us as "no message
//  appeared", which is a fair description of a message you cannot
//  read.
//
//  This has now regressed once. If it goes missing again the symptom
//  is silent: nothing errors, nothing logs, the app simply answers
//  half its users in the wrong language. ValidationLanguageTest
//  exists to catch that.
//
//  Only the rules this app actually uses are translated. Laravel
//  falls back to English for anything absent, so an untranslated
//  rule degrades rather than breaking.
// ══════════════════════════════════════════════════════════════════

return [

    'required'      => 'حقل :attribute مطلوب.',
    'required_if'   => 'حقل :attribute مطلوب في هذه الحالة.',
    'required_with' => 'حقل :attribute مطلوب.',
    'present'       => 'حقل :attribute مطلوب.',
    'confirmed'     => 'تأكيد :attribute غير مطابق.',
    'email'         => 'يرجى إدخال بريد إلكتروني صحيح.',
    'unique'        => 'هذا الـ:attribute مستخدم بالفعل.',
    'exists'        => 'الـ:attribute المختار غير صالح.',
    'integer'       => 'يجب أن يكون :attribute رقماً صحيحاً.',
    'numeric'       => 'يجب أن يكون :attribute رقماً.',
    'date'          => 'يجب أن يكون :attribute تاريخاً صحيحاً.',
    'string'        => 'يجب أن يكون :attribute نصاً.',
    'array'         => 'يجب أن يكون :attribute قائمة.',
    'in'            => 'الـ:attribute المختار غير صالح.',
    'boolean'       => 'يجب أن يكون :attribute صح أو خطأ.',
    'current_password' => 'كلمة المرور الحالية غير صحيحة.',

    // File uploads (Excel import, ImportUploadRequest).
    'file'       => 'يجب أن يكون :attribute ملفاً.',
    'uploaded'   => 'تعذّر رفع :attribute. جرّب ملفاً أصغر.',
    'mimes'      => 'يجب أن يكون :attribute من نوع: :values.',
    'extensions' => 'يجب أن يكون :attribute من نوع: :values.',

    'min' => [
        'numeric' => 'يجب ألا يقل :attribute عن :min.',
        'string'  => 'يجب ألا يقل :attribute عن :min حرفاً.',
        'array'   => 'يجب ألا يقل :attribute عن :min عنصراً.',
    ],

    'max' => [
        'numeric' => 'يجب ألا يزيد :attribute عن :max.',
        'string'  => 'يجب ألا يزيد :attribute عن :max حرفاً.',
        'array'   => 'يجب ألا يزيد :attribute عن :max عنصراً.',
        'file'    => 'يجب ألا يزيد حجم :attribute عن :max كيلوبايت.',
    ],

    'after_or_equal'  => 'يجب أن يكون :attribute في :date أو بعده.',
    'before_or_equal' => 'يجب أن يكون :attribute في :date أو قبله.',

    // Inventory purchase quantities — see App\Rules\HalfStepQuantity.
    'half_step_qty' => 'يجب أن تكون الكمية رقماً صحيحاً أو نصفاً (مثل 1 أو 1.5 أو 2 أو 2.5).',

    // Sales Invoice with no customer — see StoreSaleRequest::messages().
    'sale_customer_required' => 'من فضلك اختر العميل لفاتورة المبيعات هذه. (للبيع بدون عميل استخدم البيع النقدي.)',

    // Sales date — see StoreSaleRequest::messages().
    'sale_date_not_future' => 'يمكن تسجيل البيع بتاريخ اليوم أو أي تاريخ سابق. لا يُسمح بتاريخ مستقبلي.',

    // The password rules the project applies — see
    // App\Support\PasswordRules.
    'password' => [
        'letters'       => 'يجب أن تحتوي كلمة المرور على حرف واحد على الأقل.',
        'mixed'         => 'يجب أن تحتوي كلمة المرور على حرف كبير وحرف صغير.',
        'uppercase'     => 'يجب أن تحتوي كلمة المرور على حرف إنجليزي كبير واحد على الأقل (مثل A).',
        'numbers'       => 'يجب أن تحتوي كلمة المرور على رقم واحد على الأقل.',
        'symbols'       => 'يجب أن تحتوي كلمة المرور على رمز واحد على الأقل.',
        'uncompromised' => 'ظهرت كلمة المرور هذه في تسريب بيانات. يرجى اختيار كلمة أخرى.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Field names
    |--------------------------------------------------------------------------
    |
    | Without these a message reads "حقل company_name مطلوب" — half
    | Arabic, half a database column name.
    |
    */

    'attributes' => [
        'name'                  => 'الاسم',
        'company_name'          => 'اسم الشركة',
        'email'                 => 'البريد الإلكتروني',
        'password'              => 'كلمة المرور',
        'password_confirmation' => 'تأكيد كلمة المرور',
        'current_password'      => 'كلمة المرور الحالية',
        'currency'              => 'العملة',
        'language'              => 'اللغة',
        'code'                  => 'رمز التحقق',
        'date'                  => 'التاريخ',
        'due_date'              => 'تاريخ الاستحقاق',
        'given_at'              => 'تاريخ التسليم',
        'settlement_date'       => 'تاريخ التسوية',
        'mobile'                => 'رقم الهاتف',
        'message'               => 'الرسالة',
        'type'                  => 'نوع',
        'transfer_type'         => 'نوع التحويل',
        'amount'                => 'المبلغ',
        'amount_now'            => 'المدفوع الآن',
        'qty'                   => 'الكمية',
        'useful_life_years'     => 'العمر الإنتاجي',
        'qty_produced'          => 'الكمية المنتَجة',
        'unit_price'            => 'سعر الوحدة',
        'labor_cost'            => 'تكلفة العمالة',
        'customer_id'           => 'العميل',
        'vendor_id'             => 'المورّد',
        'category_id'           => 'النوع',
        'item_id'               => 'الصنف',
        'holder_id'             => 'حامل العهدة',
        'method'                => 'طريقة الدفع',
        'vat_rate'              => 'نسبة الضريبة',
        'business_types'        => 'نوع النشاط',

        // Form fields added in the labels sweep (see ValidationLabelsTest).
        'admin_email'                            => 'البريد الإلكتروني للمسؤول',
        'admin_name'                             => 'اسم المسؤول',
        'admin_password'                         => 'كلمة مرور المسؤول',
        'bank_amount'                            => 'رصيد البنك',
        'cash_amount'                            => 'رصيد الخزينة',
        'base_unit_name'                         => 'الوحدة الأساسية',
        'business_types.*'                       => 'نوع النشاط',
        'category'                               => 'الفئة',
        'count'                                  => 'عدد مرات التكرار',
        'customers'                              => 'العملاء',
        'customers.*.amount'                     => 'رصيد العميل',
        'customers.*.customer_id'                => 'العميل',
        'direction'                              => 'الاتجاه',
        'due_in_days'                            => 'أيام حتى الاستحقاق',
        'equipment'                              => 'المعدات',
        'equipment.*.accumulated_depreciation'   => 'مجمع الإهلاك',
        'equipment.*.amount'                     => 'تكلفة المعدة',
        'equipment.*.category_id'                => 'فئة المعدة',
        'equipment.*.date'                       => 'تاريخ الشراء',
        'equipment.*.name'                       => 'اسم المعدة',
        'file'                                   => 'الملف',
        'frequency'                              => 'معدل التكرار',
        'installment_count'                      => 'عدد الأقساط',
        'installment_interval_days'              => 'الأيام بين الأقساط',
        'inventory'                              => 'مخزون أول المدة',
        'inventory.*.item_id'                    => 'الصنف',
        'inventory.*.qty'                        => 'الكمية',
        'inventory.*.unit_price'                 => 'تكلفة الوحدة',
        'is_production_labor'                    => 'عمالة الإنتاج',
        'kind'                                   => 'نوع الفئة',
        'lines'                                  => 'البنود',
        'lines.*.amount'                         => 'المبلغ',
        'lines.*.base_unit_name'                 => 'الوحدة الأساسية',
        'lines.*.category_id'                    => 'الفئة',
        'lines.*.description'                    => 'الوصف',
        'lines.*.item_id'                        => 'الصنف',
        'lines.*.purchase_line_id'               => 'بند الشراء',
        'lines.*.qty'                            => 'الكمية',
        'lines.*.qty_per_uom'                    => 'عدد الوحدات بداخله',
        'lines.*.sale_line_id'                   => 'بند البيع',
        'lines.*.unit_price'                     => 'سعر الوحدة',
        'lines.*.uom'                            => 'الوحدة',
        'lines.*.vat_rate'                       => 'نسبة الضريبة',
        'lines.*.withholding_rate'               => 'نسبة ضريبة الخصم',
        'materials'                              => 'الخامات',
        'materials.*.item_id'                    => 'الخامة',
        'materials.*.qty'                        => 'كمية الخامة',
        'mode'                                   => 'طريقة السداد',
        'name_ar'                                => 'الاسم بالعربية',
        'note'                                   => 'الملاحظة',
        'opening_date'                           => 'تاريخ بداية الاستخدام',
        'owner_id'                               => 'المالك',
        'payment_channel_id'                     => 'حساب الدفع',
        'phone'                                  => 'رقم الهاتف',
        'qty_per_uom'                            => 'عدد الوحدات بداخله',
        'refund_method'                          => 'طريقة الاسترداد',
        'sale_id'                                => 'الفاتورة',
        'sale_kind'                              => 'نوع البيع',
        'sales_channel_id'                       => 'قناة البيع',
        'suppliers'                              => 'الموردون',
        'suppliers.*.amount'                     => 'رصيد المورد',
        'suppliers.*.vendor_id'                  => 'المورد',
        'trial_ends_at'                          => 'تاريخ انتهاء التجربة',
        'uom'                                    => 'الوحدة',
    ],

];
