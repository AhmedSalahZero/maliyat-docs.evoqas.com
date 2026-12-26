<script setup>
// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — InventoryPurchases/Index.vue
//  Location: resources/js/Pages/App/InventoryPurchases/Index.vue
//
//  Ports ledger-prototype-v8.html's renderInventoryForm() — same
//  UOM-aware line table as the prototype: Item, Qty (in purchase
//  units, e.g. "how many cartons"), UOM name (e.g. "Carton"),
//  "= [N] [base unit]" (e.g. "= 24 unit" — how many base units per
//  purchase unit), Unit cost (price PER PURCHASE UNIT, not per
//  base unit), Line total.
//
//  Selecting an item auto-fills its last-used UOM definition (see
//  InventoryPurchaseController::createLines() — the item remembers
//  it after each purchase), matching the prototype's
//  handleItemChange() behavior exactly.
//
//  Inventory value uses weighted-average cost — see the Inventory
//  Statement report for the quantity/value per SKU this feeds.
//
//  Same Edit/Delete/rename patterns as Sales/Expenses.
// ══════════════════════════════════════════════════════════════════

import { ref, computed, watch } from 'vue';
import { Head, useForm, usePage, Link, router } from '@inertiajs/vue3';
import axios from 'axios';
import AppLayout from '@/Layouts/AppLayout.vue';
import FormInstructions from '@/Components/App/FormInstructions.vue';
import AppIcon from '@/Components/App/AppIcon.vue';
import ComboSelect from '@/Components/App/ComboSelect.vue';
import PaymentMethodField from '@/Components/App/PaymentMethodField.vue';
import EditPaymentsPanel from '@/Components/App/EditPaymentsPanel.vue';
import ConfirmDialog from '@/Components/App/ConfirmDialog.vue';
import RenameModal from '@/Components/App/RenameModal.vue';
import ReturnModal from '@/Components/App/ReturnModal.vue';
import { useAppTranslations } from '@/composables/useAppTranslations';
import { useMoneyFormat } from '@/composables/useMoneyFormat';
import { todayIso, addDaysIso } from '@/Utils/date';
import { isUnusualVat } from '@/Utils/vat';
import { scrollToForm, scrollToProblem } from '@/composables/useScrollToForm';
import { usePermissions } from '@/composables/usePermissions';
import { useBusinessType } from '@/composables/useBusinessType';

const props = defineProps({
    vendors:  { type: Array, required: true },
    items:    { type: Array, required: true }, // each: {id, name, uom, qty_per_uom, base_unit_name}
    paymentChannels: { type: Array, required: true },
    purchases: { type: Object, required: true },
});

const page = usePage();
const { t, locale } = useAppTranslations();

// The form card, so pressing Edit can bring the FORM into view
// rather than the top of the document — see useScrollToForm.
const formCard = ref(null);

// Delete is company-admin only — mirrors Controller::authorizeDelete().
const { canDelete } = usePermissions();
const { isProduction } = useBusinessType();
const { currency, money } = useMoneyFormat();

// Laravel's pagination links come as e.g. "&laquo; Previous" / "Next
// &raquo;" — decoding just these two known-safe arrow entities lets
// us render the label as plain (auto-escaped) text instead of
// v-html, which is unsafe by default (see QA audit L-1).
function paginationLabel(label) {
    return label.replace(/&laquo;/g, '«').replace(/&raquo;/g, '»');
}

function fmt(template, repl) {
    return Object.entries(repl).reduce((s, [k, v]) => s.replace(`:${k}`, v), template);
}

const vendorList = ref([...props.vendors]);
const itemList = ref([...props.items]);
// The page stays open after a save, so the list has to follow the server:
// units and average cost change with every purchase.
watch(() => props.items, (items) => { itemList.value = [...items]; });
const channelList = ref([...props.paymentChannels]);
const creatingVendor = ref(false);
const creatingItemForRow = ref(null);
const creatingChannel = ref(false);

// Transient — deliberately kept outside form.lines so it's never
// submitted as part of the purchase itself. Read once, at the
// moment a brand-new item is actually created (see createItem());
// meaningless once an existing item is picked instead.
const newItemIsRawMaterial = ref({});

const editingPurchase = ref(null);

function newLine() {
    return {
        item_id: null, qty: null, uom: 'Carton', qty_per_uom: 1, base_unit_name: 'unit', unit_price: null,
        // VAT % and Credit Withholding Tax % of THIS line.
        vat_rate: 0, withholding_rate: 0,
    };
}

const defaultFormState = () => ({
    vendor_id: null,
    date: todayIso(),
    lines: [newLine()],
    mode: 'now',
    method: 'cash',
    payment_channel_id: null,
    amount_now: null,
    due_in_days: 14,
    installment_count: 3,
    installment_interval_days: 30,
    // Listed so an edit save sends the saved due date instead of wiping it.
    due_date: null,
});

const form = useForm(defaultFormState());

// Fields that have their own message under them. Problems on single
// lines (quantity, price, item) are shown together under the table:
// blank rows are dropped before sending, so the server's row numbers
// do not always match the rows on screen. Anything else is shown above
// the Save button, so a refused save is never silent.
const shownErrorKeys = ['date', 'vendor_id', 'lines', 'amount_now', 'due_date'];
const isLineError = (key) => /^lines\.\d+\./.test(key);
const lineErrors = computed(() =>
    [...new Set(Object.entries(form.errors).filter(([key]) => isLineError(key)).map(([, message]) => message))]
);
const otherErrors = computed(() =>
    [...new Set(Object.entries(form.errors)
        .filter(([key]) => !shownErrorKeys.includes(key) && !isLineError(key))
        .map(([, message]) => message))]
);

// ── VAT and Credit Withholding Tax — per product line ────────────
// Same rules as the server (App\Support\LineTax):
//   line net         = qty x price
//   line VAT         = line net x VAT %
//   line withholding = line net x Withholding %   (before VAT)
// Each line is rounded on its own, and the bill is the sum of the
// rounded lines. `total` is what we actually owe the supplier:
// subtotal + VAT - withholding.
const r2 = (n) => Math.round((Number(n) + 1e-9) * 100) / 100;
const lineNet = (line) => r2((Number(line.qty) || 0) * (Number(line.unit_price) || 0));
const lineVat = (line) => r2(lineNet(line) * (Number(line.vat_rate) || 0) / 100);
const lineWithholding = (line) => r2(lineNet(line) * (Number(line.withholding_rate) || 0) / 100);

const subtotal = computed(() => r2(form.lines.reduce((sum, line) => sum + lineNet(line), 0)));
const vatAmount = computed(() => r2(form.lines.reduce((sum, line) => sum + lineVat(line), 0)));
const withholdingAmount = computed(() => r2(form.lines.reduce((sum, line) => sum + lineWithholding(line), 0)));
const grossTotal = computed(() => r2(subtotal.value + vatAmount.value));
const total = computed(() => r2(grossTotal.value - withholdingAmount.value));

// The small line under each product: what its VAT and withholding come to.
function lineTaxText(line) {
    const parts = [];
    if (lineVat(line) > 0) parts.push(`${t('vatAmountLbl')} ${currency.value} ${money(lineVat(line))}`);
    if (lineWithholding(line) > 0) parts.push(`${t('lineWhtAmtLbl')} ${currency.value} ${money(lineWithholding(line))}`);
    return parts.join(' · ');
}

// The unit the price is for — the name typed in the "Bought as" box
// (e.g. "Carton"). Shown beside the price so nobody has to guess
// whether the price is per carton or per piece.
function priceUnitName(line) {
    return (line.uom || '').trim() || t('inv_uom_placeholder');
}

const installmentSchedule = computed(() => {
    if (form.mode !== 'installment' || total.value <= 0) return [];
    const count = Math.max(2, Number(form.installment_count) || 2);
    const interval = Math.max(1, Number(form.installment_interval_days) || 1);
    const per = r2(total.value / count);
    let allocated = 0;
    // Counted from the document's own date, not today — the server
    // does the same, so the preview matches what is saved (audit M13).
    const startDate = form.date || todayIso();
    return Array.from({ length: count }, (_, i) => {
        const isLast = i === count - 1;
        const amt = isLast ? r2(total.value - allocated) : per;
        allocated += amt;
        return { sequence: i + 1, due_date: addDaysIso(startDate, interval * (i + 1)), amount: amt };
    });
});

function addLine() {
    // A new line starts with the same VAT % as the line above it
    // (most bills use one rate); Withholding % always starts at 0.
    const previous = form.lines[form.lines.length - 1];
    const line = newLine();
    if (previous) line.vat_rate = Number(previous.vat_rate) || 0;
    form.lines.push(line);
}
function removeLine(index) {
    if (form.lines.length <= 1) return;
    form.lines.splice(index, 1);
}

// ── Quantity: whole or half only (1, 1.5, 2, 2.5 …) ───────────────
// The server enforces the same rule (App\Rules\HalfStepQuantity);
// this just tells the user straight away, before they press Record.
function isHalfStep(value) {
    if (value === null || value === '' || value === undefined) return true;
    const doubled = Number(value) * 2;
    return Number.isFinite(doubled) && Math.abs(doubled - Math.round(doubled)) < 0.000001;
}

// Up to two decimals, no trailing zeros: 36, 1.5, 0.25.
function plainNumber(v) {
    return String(Math.round((Number(v) || 0) * 100) / 100);
}

// The plain-language sentence under each line, e.g.
// "10 Carton × 24 = 240 piece will be added to stock"
// "Price 240.00 per Carton = 10.00 per piece".
function lineExplain(line) {
    const qty = Number(line.qty) || 0;
    const per = Number(line.qty_per_uom) || 0;
    if (!line.item_id || qty <= 0 || per <= 0) return null;

    const buyUnit   = (line.uom || '').trim() || t('inv_uom_placeholder');
    const pieceUnit = (line.base_unit_name || '').trim() || t('inv_piece_placeholder');

    const stockText = t('inv_line_stock', {
        qty: plainNumber(qty), buyUnit, per: plainNumber(per),
        stock: plainNumber(qty * per), pieceUnit,
    });

    const price = Number(line.unit_price) || 0;
    const costText = price > 0
        ? t('inv_line_cost', {
            currencyA: currency.value, price: money(price), buyUnit,
            currencyB: currency.value, each: money(price / per), pieceUnit,
        })
        : '';

    return { stockText, costText };
}

// An item nobody has bought yet carries the server's starting values, which
// say nothing about how it is packed.
function hasOwnUnit(item) {
    return !!item?.uom
        && !(item.uom === 'Carton' && Number(item.qty_per_uom) === 1 && item.base_unit_name === 'unit');
}

// The unit each line got from its item, not from the user.
const filledUnits = new WeakMap();

// Another item has a different pack, so a unit filled in by the last one
// goes back to the start. One the user typed or changed stays.
function dropFilledUnit(line) {
    const filled = filledUnits.get(line);
    filledUnits.delete(line);

    if (filled && line.uom === filled.uom && Number(line.qty_per_uom) === filled.qty_per_uom && line.base_unit_name === filled.base_unit_name) {
        const { uom, qty_per_uom, base_unit_name } = newLine();
        Object.assign(line, { uom, qty_per_uom, base_unit_name });
    }
}

// Selecting an item pre-fills its last-used UOM definition. Without one,
// what was typed on the line stays.
function onItemChange(index, itemId) {
    const line = form.lines[index];
    const item = itemList.value.find((i) => i.id === itemId);
    line.item_id = itemId;
    if (!item) return;

    if (hasOwnUnit(item)) {
        const unit = { uom: item.uom, qty_per_uom: Number(item.qty_per_uom) || 1, base_unit_name: item.base_unit_name ?? 'unit' };
        Object.assign(line, unit);
        filledUnits.set(line, unit);
    } else {
        dropFilledUnit(line);
    }
}

async function createVendor(name) {
    creatingVendor.value = true;
    try {
        const { data } = await axios.post(route('app.vendors.store'), { name, type: 'vendor' }, { headers: { Accept: 'application/json' } });
        vendorList.value.push(data);
        form.vendor_id = data.id;
    } finally {
        creatingVendor.value = false;
    }
}

async function createItem(name, rowIndex) {
    creatingItemForRow.value = rowIndex;
    try {
        const type = newItemIsRawMaterial.value[rowIndex] ? 'raw_material' : 'trading';
        const { data } = await axios.post(route('app.items.store'), { name, type }, { headers: { Accept: 'application/json' } });
        itemList.value.push(data);
        // Only the item: a new one has no unit of its own yet, and what was
        // typed on the line (pieces per carton, unit, price) must stay.
        form.lines[rowIndex].item_id = data.id;
        dropFilledUnit(form.lines[rowIndex]);
    } finally {
        creatingItemForRow.value = null;
        delete newItemIsRawMaterial.value[rowIndex];
    }
}

async function createChannel(name) {
    creatingChannel.value = true;
    try {
        const { data } = await axios.post(route('app.payment-channels.store'), { name }, { headers: { Accept: 'application/json' } });
        channelList.value.push(data);
        form.payment_channel_id = data.id;
    } finally {
        creatingChannel.value = false;
    }
}

// ── Rename vendor (pencil) ───────────────────────────────────────
const selectedVendor = computed(() => vendorList.value.find((v) => v.id === form.vendor_id) ?? null);
const showRenameVendor = ref(false);
const renaming = ref(false);

async function saveRenameVendor(newName) {
    if (!selectedVendor.value) return;
    renaming.value = true;
    try {
        const { data } = await axios.patch(route('app.vendors.update', selectedVendor.value.id), { name: newName }, { headers: { Accept: 'application/json' } });
        const idx = vendorList.value.findIndex((v) => v.id === data.id);
        if (idx !== -1) vendorList.value[idx] = data;
        showRenameVendor.value = false;
    } finally {
        renaming.value = false;
    }
}

// After a payment is added/corrected/removed inside the edit form the
// page data is refreshed, but the record held here was an old copy, so
// the payment list and balance kept showing the old figures.
watch(() => props.purchases.data, (rows) => {
    if (!editingPurchase.value) return;
    const fresh = rows.find((row) => row.id === editingPurchase.value.id);
    if (!fresh) return;

    // A payment recorded in the panel below moves the due date to the next
    // installment. A date typed before that stays only when it is later than
    // the new one: an earlier date was about the installment just paid.
    const before = editingPurchase.value.due_date ?? null;
    const now = fresh.due_date ?? null;
    if (form.due_date === before || (now !== before && !(form.due_date > now))) form.due_date = now;
    editingPurchase.value = fresh;
});

function startEdit(purchase) {
    editingPurchase.value = purchase;
    form.vendor_id = purchase.vendor_id;
    form.date = purchase.date;
    form.lines = purchase.lines.length
        ? purchase.lines.map((l) => ({
            ...l,
            vat_rate: Number(l.vat_rate) || 0,
            withholding_rate: Number(l.withholding_rate) || 0,
        }))
        : [newLine()];
    form.due_date = editingPurchase.value?.due_date ?? null;
    form.clearErrors();
    scrollToForm(formCard);
}

function cancelEdit() {
    editingPurchase.value = null;
    Object.assign(form, defaultFormState());
    form.clearErrors();
}

// What the "… recorded." line says. Captured when Save is pressed,
// because the form is emptied the moment the save succeeds (the line
// used to print a blank name and "EGP 0.00").
const recordedLine = ref('');

function submit() {
    recordedLine.value = `${selectedVendor.value?.name ?? ''} — ${currency.value} ${money(total.value)}`;
    if (editingPurchase.value) {
        prepareEditSubmit();
    } else {
        submitCreate();
    }
}

// The box above Save that says why a save was refused.
const saveProblems = ref(null);

function submitCreate() {
    form.transform((data) => ({
        ...data,
        lines: data.lines.filter((l) => l.item_id && Number(l.qty) !== 0),
    })).post(route('app.inventory-purchases.store'), {
        preserveScroll: true,
        onSuccess: () => Object.assign(form, defaultFormState()),
        onError: () => scrollToProblem(saveProblems, formCard),
    });
}

function doSubmitEdit(id) {
    form.transform((data) => ({
        vendor_id: data.vendor_id,
        date: data.date,
        lines: data.lines.filter((l) => l.item_id && Number(l.qty) !== 0),
        // Only a date the user changed: a payment recorded on another screen
        // since the form was opened has already moved the stored one. One that
        // is now before the record's own date is sent, to be refused.
        ...(data.due_date === (editingPurchase.value?.due_date ?? null) && !(data.due_date && data.date > data.due_date)
            ? {}
            : { due_date: data.due_date || null }),
    })).put(route('app.inventory-purchases.update', id), {
        preserveScroll: true,
        onSuccess: () => cancelEdit(),
        onError: () => scrollToProblem(saveProblems, formCard),
    });
}

// ── Confirm dialogs ─────────────────────────────────────────────
const confirmDialog = ref({ open: false, title: '', message: '', danger: false, action: null });

function prepareEditSubmit() {
    const purchase = editingPurchase.value;
    const newTotal = total.value;
    const paid = purchase.paid_amount;

    if (paid <= 0.004) {
        doSubmitEdit(purchase.id);
        return;
    }

    const diff = newTotal - paid;
    const message = diff >= 0
        ? fmt(t('editConfirmDeficitPayable'), { paid: `${currency.value} ${money(paid)}`, total: `${currency.value} ${money(newTotal)}`, amount: `${currency.value} ${money(diff)}` })
        : fmt(t('editConfirmSurplusPayable'), { paid: `${currency.value} ${money(paid)}`, total: `${currency.value} ${money(newTotal)}`, amount: `${currency.value} ${money(Math.abs(diff))}` });

    confirmDialog.value = { open: true, title: t('saveChangesBtn'), message, danger: false, action: () => doSubmitEdit(purchase.id) };
}

function confirmDelete(purchase) {
    const message = purchase.payments_count > 0
        ? fmt(t('deleteConfirmWithPayments'), { count: purchase.payments_count, amount: `${currency.value} ${money(purchase.paid_amount)}` })
        : t('deleteConfirmSimple');

    confirmDialog.value = {
        open: true, title: t('deleteBtn'), message, danger: true,
        action: () => router.delete(route('app.inventory-purchases.destroy', purchase.id), { preserveScroll: true }),
    };
}

// ── Purchase returns — "Apply quantity return" ──────────────────
const showReturn = ref(false);
const returnPurchase = ref(null);

function openReturn(purchase) {
    returnPurchase.value = purchase;
    showReturn.value = true;
}

// Something on the purchase can still go back (opening stock can't
// have returns at all).
function canReturn(purchase) {
    return !purchase.is_opening_balance
        && (purchase.lines || []).some((line) => Number(line.qty) - Number(line.returned_qty || 0) > 0.0049);
}

function returnRefundLabel(r) {
    if (!(r.refund_amount > 0)) return '';
    return r.refund_method === 'credit' ? t('returnKeptCreditLbl') : t('returnRefundedLbl');
}

function confirmDeleteReturn(r) {
    confirmDialog.value = {
        open: true, title: t('returnDeleteBtn'), message: t('returnDeleteConfirm'), danger: true,
        action: () => router.delete(route('app.purchase-returns.destroy', r.id), { preserveScroll: true }),
    };
}

function onConfirmDialogConfirm() {
    confirmDialog.value.action?.();
}
</script>

<template>
    <Head :title="t('action_inventory_title')" />

    <AppLayout>
        <div class="page-header">
            <h1>{{ t('action_inventory_title') }}</h1>
        </div>

        <FormInstructions
            v-if="!editingPurchase"
            form-key="inventory"
            :steps="['howto_inventory_1', 'howto_inventory_2', 'howto_inventory_3', 'howto_inventory_4', 'howto_inventory_5']"
            tip-key="howto_inventory_tip"
        />

        <div ref="formCard" class="card card--stock">
            <div v-if="editingPurchase" class="alert info">{{ t('editingBanner') }}</div>

            <div class="field-row" style="margin-bottom: 4px;">
                <div class="field">
                    <label>{{ t('dateLbl') }}</label>
                    <input v-model="form.date" type="date" :max="todayIso()" class="inp-date" style="width: 15rem;">
                </div>
            </div>
            <div v-if="form.errors.date" class="form-error">{{ form.errors.date }}</div>

            <div class="sentence">
                {{ t('buyFrom') }}
                <ComboSelect v-model="form.vendor_id" :options="vendorList" :creating="creatingVendor"
                             :placeholder="t('selectPlaceholder')" :add-new-label="t('addNewVendor')" @create="createVendor" />
                <button v-if="selectedVendor" type="button" class="inline-icon-btn" :title="t('renameTitle')" :aria-label="t('renameTitle')" @click="showRenameVendor = true">
                    <AppIcon name="pencil" />
                </button>
            </div>
            <div v-if="form.errors.vendor_id" class="form-error">{{ form.errors.vendor_id }}</div>

            <!-- Always-visible explanation of "Bought as" / "Each one
                 contains" / price — owner feedback: the UOM fields were
                 not self-explanatory. -->
            <div class="uom-explain">
                <div class="uom-explain__title">{{ t('inv_explain_title') }}</div>
                <ul>
                    <li>{{ t('inv_explain_1') }}</li>
                    <li>{{ t('inv_explain_2') }}</li>
                    <li><strong>{{ t('inv_explain_3') }}</strong></li>
                    <li>{{ t('inv_explain_4') }}</li>
                </ul>
                <div class="uom-explain__example">{{ t('inv_explain_example') }}</div>
            </div>

            <table class="lines lines--purchase">
                <colgroup>
                    <col class="col-item"><col class="col-qty"><col class="col-uom"><col class="col-equals"><col class="col-price"><col class="col-total"><col class="col-rm">
                </colgroup>
                <thead>
                    <tr>
                        <th>{{ t('itemLbl') }}</th>
                        <th>{{ t('inv_qty_lbl') }}</th>
                        <th>{{ t('inv_uom_lbl') }}</th>
                        <th>{{ t('inv_contains_lbl') }}</th>
                        <th>{{ t('inv_price_lbl') }}</th>
                        <th>{{ t('lineTotalLbl') }}</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <template v-for="(line, index) in form.lines" :key="index">
                    <tr>
                        <td :data-label="t('itemLbl')">
                            <ComboSelect
                                :model-value="line.item_id"
                                :options="itemList"
                                :creating="creatingItemForRow === index"
                                :placeholder="t('selectPlaceholder')"
                                :add-new-label="t('addNewItem')"
                                :inline="false"
                                @update:model-value="(val) => onItemChange(index, val)"
                                @create="(name) => createItem(name, index)"
                            />
                            <label v-if="isProduction" class="raw-material-check" @mousedown.prevent>
                                <input type="checkbox" v-model="newItemIsRawMaterial[index]">
                                {{ t('newItemIsRawMaterialLbl') }}
                            </label>
                        </td>
                        <td :data-label="t('inv_qty_lbl')">
                            <input v-model.number="line.qty" type="number" min="0.5" step="0.5" placeholder="1"
                                   :class="{ 'inp-invalid': !isHalfStep(line.qty) }">
                            <div v-if="!isHalfStep(line.qty)" class="line-error">{{ t('inv_qty_half_error') }}</div>
                            <div v-else-if="form.errors[`lines.${index}.qty`]" class="line-error">{{ form.errors[`lines.${index}.qty`] }}</div>
                        </td>
                        <td :data-label="t('inv_uom_lbl')"><input v-model="line.uom" type="text" :placeholder="t('inv_uom_placeholder')"></td>
                        <td :data-label="t('inv_contains_lbl')">
                            <span class="equals-cell">
                                <span>=</span>
                                <input v-model.number="line.qty_per_uom" data-role="qtyperuom" type="number" min="0" placeholder="24">
                                <input v-model="line.base_unit_name" data-role="baseunit" type="text" :placeholder="t('inv_piece_placeholder')">
                            </span>
                        </td>
                        <td :data-label="`${t('inv_price_lbl')} (${priceUnitName(line)})`">
                            <!-- The unit name sits right beside the price so it is
                                 always clear what the price is FOR. -->
                            <span class="price-cell">
                                <input v-model.number="line.unit_price" type="number" min="0" step="0.01" placeholder="0.00">
                                <span class="price-cell__unit" :title="t('inv_price_per', { unit: priceUnitName(line) })">{{ t('inv_price_per', { unit: priceUnitName(line) }) }}</span>
                            </span>
                        </td>
                        <td class="linetotal" :data-label="t('lineTotalLbl')">{{ currency }} {{ money((line.qty || 0) * (line.unit_price || 0)) }}</td>
                        <td class="rm-cell"><button type="button" class="rm-line" @click="removeLine(index)">✕</button></td>
                    </tr>
                    <!-- VAT % and Credit Withholding Tax % of this product line -->
                    <tr class="line-tax">
                        <td colspan="7">
                            <div class="line-tax__box">
                                <label class="line-tax__field">
                                    <span>{{ t('lineVatPctLbl') }}</span>
                                    <input v-model.number="line.vat_rate" type="number" min="0" max="100" step="0.5" placeholder="0">
                                </label>
                                <label class="line-tax__field">
                                    <span>{{ t('lineWhtPctPurchLbl') }}</span>
                                    <input v-model.number="line.withholding_rate" type="number" min="0" max="100" step="0.5" placeholder="0">
                                </label>
                                <span v-if="lineTaxText(line)" class="line-tax__amounts">{{ lineTaxText(line) }}</span>
                            </div>
                            <div v-if="isUnusualVat(line.vat_rate)" class="line-warning">{{ t('unusualVatWarning', { rate: Number(line.vat_rate) }) }}</div>
                        </td>
                    </tr>
                    <!-- What this line actually does, in words. -->
                    <tr v-if="lineExplain(line)" class="line-explain">
                        <td colspan="7">
                            <span>{{ lineExplain(line).stockText }}</span>
                            <span v-if="lineExplain(line).costText" class="line-explain__cost">{{ lineExplain(line).costText }}</span>
                        </td>
                    </tr>
                    </template>
                </tbody>
            </table>
            <button type="button" class="addline-btn" @click="addLine">{{ t('addLineBtn') }}</button>
            <div v-if="form.errors.lines" class="form-error">{{ form.errors.lines }}</div>
            <div v-for="message in lineErrors" :key="message" class="form-error">{{ message }}</div>

            <div class="form-hint" style="margin-top: 10px;">{{ t('lineTaxHintPurch') }}</div>

            <div style="margin-top: 6px;">
                <div style="display: flex; justify-content: space-between; padding: 4px 0; color: var(--color-text-muted); font-size: 13.5px;">
                    <span>{{ t('subtotalLbl') }}</span><span class="mono">{{ currency }} {{ money(subtotal) }}</span>
                </div>
                <div style="display: flex; justify-content: space-between; padding: 4px 0; color: var(--color-text-muted); font-size: 13.5px;">
                    <span>{{ t('vatAmountLbl') }}</span><span class="mono">{{ currency }} {{ money(vatAmount) }}</span>
                </div>
                <!-- Credit Withholding Tax: only shown when some line has one -->
                <template v-if="withholdingAmount > 0">
                    <div style="display: flex; justify-content: space-between; padding: 4px 0; color: var(--color-text-muted); font-size: 13.5px;">
                        <span>{{ t('totalInclVatLbl') }}</span><span class="mono">{{ currency }} {{ money(grossTotal) }}</span>
                    </div>
                    <div style="display: flex; justify-content: space-between; padding: 4px 0; color: var(--color-text-muted); font-size: 13.5px;">
                        <span>{{ t('lessWhtPurchLbl') }}</span><span class="mono">− {{ currency }} {{ money(withholdingAmount) }}</span>
                    </div>
                </template>
                <div style="display: flex; justify-content: space-between; padding: 6px 0 0; font-weight: 600; font-size: 17px; color: var(--color-primary-dark);">
                    <span>{{ withholdingAmount > 0 ? t('netDueToSupplierLbl') : t('totalInclVatLbl') }}</span><span class="mono">{{ currency }} {{ money(total) }}</span>
                </div>
            </div>

            <div v-if="!editingPurchase" class="paymode-block">
                <div class="muted-inline" style="margin-bottom: 8px;">{{ t('paymentLbl') }}</div>
                <div class="toggle-btns">
                    <button type="button" :class="{ active: form.mode === 'now' }" @click="form.mode = 'now'">{{ t('payNowLbl') }}</button>
                    <button type="button" :class="{ active: form.mode === 'later' }" @click="form.mode = 'later'">{{ t('payLaterLbl') }}</button>
                    <button type="button" :class="{ active: form.mode === 'partial' }" @click="form.mode = 'partial'">{{ t('payPartialLbl') }}</button>
                    <button type="button" :class="{ active: form.mode === 'installment' }" @click="form.mode = 'installment'">{{ t('payInstallmentLbl') }}</button>
                </div>

                <div v-if="form.mode === 'now'" class="paymode-sub">
                    <PaymentMethodField v-model="form.method" v-model:channel-id="form.payment_channel_id"
                        :channels="channelList" :creating-channel="creatingChannel" @create-channel="createChannel" />
                </div>
                <div v-else-if="form.mode === 'later'" class="paymode-sub">
                    <span>{{ t('dueInLbl') }}</span>
                    <input v-model.number="form.due_in_days" type="number" class="inp-days">
                    <span>{{ t('daysLbl') }}</span>
                </div>
                <div v-else-if="form.mode === 'partial'" class="paymode-sub">
                    <span>{{ t('amountNowLbl') }}</span>
                    <span class="muted-inline">{{ currency }}</span>
                    <input v-model.number="form.amount_now" type="number" step="0.01" class="inp-money">
                    <PaymentMethodField v-model="form.method" v-model:channel-id="form.payment_channel_id"
                        :channels="channelList" :creating-channel="creatingChannel" @create-channel="createChannel" />
                    <span>{{ t('remainderDueLbl') }}</span>
                    <input v-model.number="form.due_in_days" type="number" class="inp-days">
                    <span>{{ t('daysLbl') }}</span>
                </div>
                <div v-if="form.errors.amount_now" class="form-error">{{ form.errors.amount_now }}</div>

                <div v-if="form.mode === 'installment'" class="paymode-sub">
                    <span>{{ t('numInstallmentsLbl') }}</span>
                    <input v-model.number="form.installment_count" type="number" min="2" class="inp-count">
                    <span>{{ t('everyDaysLbl') }}</span>
                    <input v-model.number="form.installment_interval_days" type="number" min="1" class="inp-days">
                    <span>{{ t('daysLbl') }}</span>
                </div>
                <ul v-if="form.mode === 'installment' && installmentSchedule.length" class="installment-preview">
                    <li v-for="row in installmentSchedule" :key="row.sequence">
                        #{{ row.sequence }} — {{ currency }} {{ money(row.amount) }} {{ t('installmentPlanNote') }} {{ row.due_date }}
                    </li>
                </ul>
            </div>

            <!-- Due date, edit only. On a NEW record the date is
                 implied by the payment mode above ("due in 30 days"),
                 but once the record exists that mode is history — what
                 remains is a concrete date, and it has to be
                 correctable. -->
            <div v-if="editingPurchase" class="field-row edit-due">
                <div class="field">
                    <label for="edit-due-date">{{ t('dueDateLbl') }}</label>
                    <input id="edit-due-date" v-model="form.due_date" type="date" class="inp-date" style="width: 15rem;">
                    <p v-if="!editingPurchase.has_installments" class="form-hint">{{ t('dueDateNoneHint') }}</p>
                </div>
            </div>
            <div v-if="form.errors.due_date" class="form-error">{{ form.errors.due_date }}</div>

            <!-- Payments on the saved record. The mode picker above is
                 creation-only by design (it describes how a NEW record
                 should be settled); once the record exists what's real
                 is its list of payments, which this panel shows and
                 lets you correct. -->
            <EditPaymentsPanel
                v-if="editingPurchase"
                :payments="editingPurchase.payments || []"
                :total="Number(editingPurchase.amount)"
                :currency="currency"
                direction="out"
                payable-type="inventory_purchase"
                :payable-id="editingPurchase.id"
                :channels="channelList"
                :creating-channel="creatingChannel"
                @create-channel="createChannel"
            />

            <!-- What is wrong with a line is said again here: the table can be
                 far above the button. Then any server problem with no message
                 of its own above
                 (e.g. instalment count, payment method) — so a refused
                 save is never silent. -->
            <div v-if="otherErrors.length || lineErrors.length" ref="saveProblems" class="alert warning save-problems" style="margin-top: 12px;">
                <div v-for="message in [...lineErrors, ...otherErrors]" :key="message">{{ message }}</div>
            </div>

            <div class="submit-row" style="display: flex; gap: 10px;">
                <button type="button" class="btn btn-ghost" v-if="editingPurchase" @click="cancelEdit">{{ t('cancelEditBtn') }}</button>
                <button type="button" :disabled="form.processing" @click="submit">
                    {{ editingPurchase ? t('saveChangesBtn') : t('recordPurchaseBtn') }}
                </button>
            </div>
            <div v-if="form.recentlySuccessful && recordedLine" class="status-line">
                {{ recordedLine }} {{ t('recordedNote') }}
            </div>
        </div>

        <h3 class="sub">{{ t('recentPurchasesTitle') }}</h3>
        <div v-if="props.purchases.data.length === 0" class="empty">{{ t('noPurchasesYet') }}</div>
        <div v-else class="settle-list">
            <div v-for="purchase in props.purchases.data" :key="purchase.id" class="settle-item">
                <div class="settle-top">
                    <div>
                        <div class="who">{{ purchase.vendor }}</div>
                        <div class="meta">
                            {{ purchase.date }} ·
                            <span :class="purchase.is_paid ? 'text-success' : 'text-warning'">
                                {{ t('paidLbl') }} {{ currency }} {{ money(purchase.paid_amount) }} / {{ currency }} {{ money(purchase.amount) }}
                            </span>
                            <span v-if="purchase.withholding_amount > 0"> · {{ t('lineWhtAmtLbl') }} {{ currency }} {{ money(purchase.withholding_amount) }}</span>
                        </div>
                    </div>
                    <div>
                        <span class="amt">{{ currency }} {{ money(purchase.amount) }}</span>
                        <button v-if="canReturn(purchase)" type="button" class="btn btn-ghost btn-sm" @click="openReturn(purchase)">{{ t('returnBtn') }}</button>
                        <!-- An opening balance line is corrected on Settings > Opening Balance only. -->
                        <template v-if="!purchase.is_opening_balance">
                            <button type="button" class="btn btn-ghost btn-sm" :disabled="purchase.returns?.length > 0" :title="purchase.returns?.length > 0 ? t('returnLockedHint') : ''" @click="startEdit(purchase)">{{ t('editBtn') }}</button>
                            <button v-if="canDelete" type="button" class="btn btn-ghost btn-sm" style="color: var(--color-danger);" :disabled="purchase.returns?.length > 0" :title="purchase.returns?.length > 0 ? t('returnLockedHint') : ''" @click="confirmDelete(purchase)">{{ t('deleteBtn') }}</button>
                        </template>
                        <Link v-else :href="route('app.opening-balance.index')" class="btn btn-ghost btn-sm">{{ t('ob_edit_in_settings') }}</Link>
                    </div>
                </div>

                <!-- Goods sent back to the supplier after this purchase -->
                <div v-if="purchase.returns?.length" class="return-rows">
                    <div v-for="r in purchase.returns" :key="r.id" class="return-row">
                        <span>
                            {{ t('purchaseReturnRowLbl') }} · {{ r.date }} ·
                            <strong>{{ currency }} {{ money(r.amount) }}</strong>
                            <template v-if="returnRefundLabel(r)"> · {{ returnRefundLabel(r) }} {{ currency }} {{ money(r.refund_amount) }}</template>
                        </span>
                        <button v-if="canDelete" type="button" class="btn btn-ghost btn-sm" style="color: var(--color-danger);" @click="confirmDeleteReturn(r)">{{ t('deleteBtn') }}</button>
                    </div>
                </div>
            </div>
        </div>

        <div v-if="props.purchases.links?.length > 3" style="display: flex; flex-wrap: wrap; gap: 6px; margin-top: 16px;">
            <template v-for="(link, i) in props.purchases.links" :key="i">
                <Link v-if="link.url" :href="link.url" class="btn btn-ghost btn-sm" :class="{ 'btn-primary': link.active }" preserve-scroll>{{ paginationLabel(link.label) }}</Link>
            </template>
        </div>

        <ConfirmDialog
            v-model:open="confirmDialog.open"
            :title="confirmDialog.title"
            :message="confirmDialog.message"
            :danger="confirmDialog.danger"
            @confirm="onConfirmDialogConfirm"
        />

        <ReturnModal
            v-model:open="showReturn"
            kind="purchase"
            :doc="returnPurchase"
            :channels="channelList"
        />

        <RenameModal
            :open="showRenameVendor"
            :title="t('renameVendorTitle')"
            :current-name="selectedVendor?.name ?? ''"
            :saving="renaming"
            @save="saveRenameVendor"
            @update:open="(val) => { showRenameVendor = val; }"
        />
    </AppLayout>
</template>

<style scoped>
.installment-preview {
    list-style: none; margin: 10px 0 0; padding: 0;
    display: flex; flex-direction: column; gap: 4px;
    font-size: 12.5px; color: var(--color-text-secondary); font-family: var(--font-mono);
}
.settle-top > div:last-child { display: flex; align-items: center; flex-wrap: wrap; justify-content: flex-end; gap: 6px; }
.return-rows { margin-top: 8px; padding-top: 8px; border-top: 1px dashed var(--color-border-input); display: flex; flex-direction: column; gap: 4px; }
.return-row { display: flex; align-items: center; justify-content: space-between; gap: 8px; font-size: 12.5px; color: var(--color-text-secondary); }
.raw-material-check {
    display: flex; align-items: center; gap: 4px;
    margin-top: 4px; font-size: 11.5px; color: var(--color-text-secondary);
    white-space: nowrap;
}
.raw-material-check input[type="checkbox"] {
    margin: 0 !important; padding: 0; width: 14px; height: 14px; flex-shrink: 0;
}
</style>
