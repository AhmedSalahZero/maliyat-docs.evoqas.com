<script setup>
// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — Settings/OpeningBalance.vue
//  Location: resources/js/Pages/App/Settings/OpeningBalance.vue
//
//  The setup screen for a company just starting to use
//  Maliyat Docs with real, pre-existing balances. Plain questions,
//  no accounting words anywhere on this page ("debit"/"credit"/
//  "journal"/"equity" never appear) — the double-entry bookkeeping
//  behind it lives entirely in OpeningBalanceService/JournalService.
//
//  Once posted, it shows what was entered (read back from the real
//  Sale/Expense/InventoryPurchase/EquipmentPurchase records it
//  created — see OpeningBalanceController::index()). A company admin
//  corrects, adds or deletes one line at a time, for six months from
//  the day the company was created (OpeningBalanceWindow). Each save
//  recalculates everything that depends on the line before it returns.
// ══════════════════════════════════════════════════════════════════

import { ref, computed, watch } from 'vue';
import { Head, useForm, usePage, router } from '@inertiajs/vue3';
import axios from 'axios';
import AppLayout from '@/Layouts/AppLayout.vue';
import FormInstructions from '@/Components/App/FormInstructions.vue';
import AppIcon from '@/Components/App/AppIcon.vue';
import ComboSelect from '@/Components/App/ComboSelect.vue';
import ConfirmDialog from '@/Components/App/ConfirmDialog.vue';
import EditPaymentsPanel from '@/Components/App/EditPaymentsPanel.vue';
import { useAppTranslations } from '@/composables/useAppTranslations';
import { useMoneyFormat } from '@/composables/useMoneyFormat';
import { useBusinessType } from '@/composables/useBusinessType';

const props = defineProps({
    header: { type: Object, required: true },
    lines: { type: [Object, null], default: null },
    customers: { type: Array, default: () => [] },
    vendors: { type: Array, default: () => [] },
    items: { type: Array, default: () => [] },
    equipmentCategories: { type: Array, default: () => [] },
    paymentChannels: { type: Array, default: () => [] },
    canManage: { type: Boolean, default: false },
    windowOpen: { type: Boolean, default: true },
    lastDay: { type: String, default: '' },
    firstActivityDate: { type: String, default: null },
});

const page = usePage();
const { t, locale } = useAppTranslations();
const { currency, money } = useMoneyFormat();

const isPosted = computed(() => props.header.status === 'posted');
const canEdit = computed(() => props.canManage && props.windowOpen);

function readableDate(value) {
    if (!value) return '';
    const date = new Date(`${value}T00:00:00`);
    if (Number.isNaN(date.getTime())) return value;
    return new Intl.DateTimeFormat(locale.value === 'ar' ? 'ar-EG-u-nu-latn' : 'en-GB', {
        day: '2-digit', month: 'short', year: 'numeric',
    }).format(date);
}
const lastDayLabel = computed(() => readableDate(props.lastDay));
const { isProduction } = useBusinessType();

// ── Quick-add lookup lists (customer / vendor / item) ─────────────
const customerList = ref([...props.customers]);
const vendorList = ref([...props.vendors]);
const itemList = ref([...props.items]);
const categoryList = ref([...props.equipmentCategories]);
const creatingCustomer = ref(null); // row index currently creating, or null
const creatingVendor = ref(null);
const creatingItem = ref(null);

// Transient — kept outside form state so it's never submitted as
// part of the opening balance itself. Read once, at the moment a
// brand-new item is actually created; meaningless once an existing
// item is picked instead. Same reasoning as the identical flag on
// the Inventory Purchase page.
const newItemIsRawMaterial = ref({});

const creatingFlag = { customer: () => creatingCustomer, vendor: () => creatingVendor, item: () => creatingItem };

async function quickAdd(kind, name, list, routeName, onDone, extra = {}) {
    try {
        const { data } = await axios.post(route(routeName), { name, ...extra }, { headers: { Accept: 'application/json' } });
        list.value.push(data);
        onDone(data.id);
    } catch {
        // Refused (a name already used shows its own message, see
        // bootstrap.js) or failed: unlock the picker so it can be used
        // again without reloading the page.
        creatingFlag[kind]().value = null;
    }
}

// Payments of the line being edited: a wrong collection or payment is
// corrected here, since the lists no longer open opening documents.
const channelList = ref([...props.paymentChannels]);
const creatingChannel = ref(false);
async function createChannel(name) {
    creatingChannel.value = true;
    try {
        const { data } = await axios.post(route('app.payment-channels.store'), { name }, { headers: { Accept: 'application/json' } });
        channelList.value.push(data);
    } catch {
        // The message, if any, is shown by bootstrap.js.
    } finally {
        creatingChannel.value = false;
    }
}

// ── Form state ─────────────────────────────────────────────────
// De-duplicated list of whatever the server rejected — see the
// template note above the submit button.
const formErrors = computed(() => [...new Set(Object.values(form.errors))]);

const form = useForm({
    opening_date: props.header.opening_date,
    cash_amount: props.header.cash_amount || null,
    bank_amount: props.header.bank_amount || null,
    customers: [{ customer_id: null, amount: null }],
    suppliers: [{ vendor_id: null, amount: null }],
    inventory: [{ item_id: null, qty: null, unit_price: null }],
    equipment: [{ name: '', category_id: null, amount: null, date: props.header.opening_date, accumulated_depreciation: null }],
});

function addRow(list, blank) {
    list.push({ ...blank });
}
function removeRow(list, idx) {
    if (list.length > 1) list.splice(idx, 1);
}

// Rounded like the server: each line is rounded to 2 decimals on its own
// (PHP round: 1.005 -> 1.01) and the total is the sum of those rounded
// lines. The screen used to add up the unrounded lines, so two lines of
// 2.88 could show a total of 5.75 instead of 5.76.
const r2 = (n) => Math.round((Number(n) + 1e-9) * 100) / 100;
// Opening stock is counted in the item's base unit (piece, kg). For an
// item bought by the carton, say so next to the row, so 10 cartons of
// 24 are entered as 240 pieces at the cost of one piece.
const packagedItem = (row) => {
    const item = itemList.value.find((i) => i.id === row.item_id);
    return item && Number(item.qty_per_uom) > 1 && item.base_unit_name ? item : null;
};
const inventoryLineTotal = (row) => r2((Number(row.qty) || 0) * (Number(row.unit_price) || 0));
const inventoryTotal = computed(() => r2(form.inventory.reduce((sum, row) => sum + inventoryLineTotal(row), 0)));

// An equipment row's date may not be later than the opening date. If the
// opening date is moved earlier, rows still holding a later date kept it,
// and Save then did nothing (the browser silently refused the date).
watch(() => form.opening_date, (openingDate) => {
    if (!openingDate) return;
    form.equipment.forEach((row) => {
        if (!row.date || row.date > openingDate) row.date = openingDate;
    });
});

function submit() {
    form.post(route('app.opening-balance.store'), { preserveScroll: true });
}

// ── Correcting a posted opening balance, one line at a time ─────────
// One modal for every kind of line. `editing.id` is null when adding.
const editing = ref(null); // { kind, id, paid }
// A fresh form for every line opened, so nothing from the last one is kept.
const lineForm = ref(useForm({}));
const lineErrors = computed(() => [...new Set(Object.values(lineForm.value.errors))]);

const blankLine = {
    'cash-bank': () => ({ cash_amount: props.header.cash_amount || 0, bank_amount: props.header.bank_amount || 0 }),
    customers: () => ({ customer_id: null, amount: null }),
    suppliers: () => ({ vendor_id: null, amount: null }),
    inventory: () => ({ item_id: null, qty: null, unit_price: null }),
    equipment: () => ({ name: '', category_id: null, amount: null, date: props.header.opening_date, accumulated_depreciation: null }),
};

const fromRow = {
    customers: (row) => ({ customer_id: row.customer_id, amount: row.amount }),
    suppliers: (row) => ({ vendor_id: row.vendor_id, amount: row.amount }),
    inventory: (row) => ({ item_id: row.item_id, qty: row.qty, unit_price: row.unit_price }),
    equipment: (row) => ({ name: row.name, category_id: row.category_id, amount: row.amount, date: row.date, accumulated_depreciation: row.accumulated_depreciation }),
};

function openLine(kind, row = null) {
    const values = row ? fromRow[kind](row) : blankLine[kind]();
    lineForm.value = useForm(values);
    editing.value = { kind, id: row?.id ?? null };
}

// Collections and payments on an opening line are ordinary later
// transactions: anyone may correct them, also when the line itself can
// no longer be edited (an employee, or after the six months).
function openPayments(kind, row) {
    lineForm.value = useForm({});
    editing.value = { kind, id: row.id, paymentsOnly: true };
}

// A new purchase date, or a type with another useful life, changes the
// depreciation before the app, which the server works out again when the
// field is empty: empty it so the figure shown is not taken for the one
// that will be kept. A figure typed after that is used as given.
const usefulLifeOf = (categoryId) => categoryList.value.find((c) => c.id === categoryId)?.useful_life_years ?? null;
watch(
    () => (editing.value?.kind === 'equipment' && editing.value.id
        ? [lineForm.value.date, usefulLifeOf(lineForm.value.category_id)] : null),
    (now, before) => {
        if (now && before && (now[0] !== before[0] || now[1] !== before[1])) {
            lineForm.value.accumulated_depreciation = null;
        }
    },
);

// The Payments window has nothing left to show once its last payment
// is removed (the page reloads with the line's new list).
watch(
    () => (editing.value?.paymentsOnly ? (editingRow.value?.payments?.length ?? 0) : null),
    (count) => {
        if (count === 0) editing.value = null;
    },
);

// Read from the page props, not copied when the window opened: after a
// payment is removed in the window the page reloads and this follows.
const editingRow = computed(() => {
    const kind = editing.value?.kind;
    if (!editing.value?.id || !['customers', 'suppliers'].includes(kind)) return null;
    return (props.lines?.[kind] ?? []).find((row) => row.id === editing.value.id) ?? null;
});
const editingPaid = computed(() => Number(editingRow.value?.paid || 0));

function closeLine() {
    if (lineForm.value.processing) return;
    editing.value = null;
}

function saveLine() {
    const { kind, id } = editing.value;
    const options = { preserveScroll: true, onSuccess: () => { editing.value = null; } };

    if (kind === 'cash-bank') {
        lineForm.value.put(route('app.opening-balance.cash-bank'), options);
    } else if (id) {
        lineForm.value.put(route('app.opening-balance.lines.update', { kind, id }), options);
    } else {
        lineForm.value.post(route('app.opening-balance.lines.store', { kind }), options);
    }
}

// ConfirmDialog closes itself before it emits "confirm", so the line
// to delete is kept apart from whether the dialog is open.
const showDelete = ref(false);
const deleteTarget = ref(null); // { kind, id }
// The recalculation runs inside the request: no second Delete meanwhile.
const deleting = ref(false);
function askDelete(kind, row) {
    if (deleting.value) return;
    deleteTarget.value = { kind, id: row.id };
    showDelete.value = true;
}
function doDelete() {
    if (!deleteTarget.value || deleting.value) return;
    const { kind, id } = deleteTarget.value;
    deleteTarget.value = null;
    deleting.value = true;
    router.delete(route('app.opening-balance.lines.destroy', { kind, id }), {
        preserveScroll: true,
        onFinish: () => { deleting.value = false; },
    });
}

const modalTitle = computed(() => ({
    'cash-bank': t('ob_cash_bank_title'),
    customers: t('ob_customers_title'),
    suppliers: t('ob_suppliers_title'),
    inventory: t('ob_inventory_title'),
    equipment: t('ob_equipment_title'),
}[editing.value?.kind] ?? ''));

const lineItem = computed(() => itemList.value.find((i) => i.id === lineForm.value.item_id) ?? null);
const lineItemPacked = computed(() => (lineItem.value && Number(lineItem.value.qty_per_uom) > 1 && lineItem.value.base_unit_name ? lineItem.value : null));
const categoryLabel = (row) => (locale.value === 'ar' && row.category_name_ar ? row.category_name_ar : row.category_name);
</script>

<template>
    <Head :title="t('opening_balance_title')" />

    <AppLayout>
        <div class="page-header">
            <h1>{{ t('opening_balance_title') }}</h1>
        </div>

        <FormInstructions
            form-key="opening"
            :steps="['howto_opening_1', 'howto_opening_2', 'howto_opening_3', 'howto_opening_4', 'howto_opening_5', 'howto_opening_6']"
            tip-key="howto_opening_tip"
        />
        <p class="ob-subtitle">{{ t('opening_balance_subtitle') }}</p>

        <!-- How long the opening balance can still be entered or corrected. -->
        <div v-if="canManage && lastDay" class="card ob-window" :class="{ 'ob-window--closed': !windowOpen }">
            {{ windowOpen ? t('ob_window_open_notice', { date: lastDayLabel }) : t('ob_window_closed_notice', { date: lastDayLabel }) }}
        </div>

        <!-- ══════════════ POSTED — one line at a time ══════════════ -->
        <template v-if="isPosted">
            <div class="card ob-posted-banner">
                <AppIcon name="box" />
                <span>{{ t('opening_balance_posted_notice') }}</span>
            </div>

            <div class="card ob-section">
                <div class="ob-section-head">
                    <h3 class="sub">{{ t('ob_cash_bank_title') }}</h3>
                    <button v-if="canEdit" type="button" class="btn btn-ghost btn-sm" @click="openLine('cash-bank')">{{ t('ob_edit') }}</button>
                </div>
                <div class="ob-summary-row"><span>{{ t('ob_date_label') }}</span><strong>{{ readableDate(header.opening_date) }}</strong></div>
                <div class="ob-summary-row"><span>{{ t('ob_cash_label') }}</span><strong>{{ currency }} {{ money(header.cash_amount) }}</strong></div>
                <div class="ob-summary-row"><span>{{ t('ob_bank_label') }}</span><strong>{{ currency }} {{ money(header.bank_amount) }}</strong></div>
            </div>

            <div v-for="section in [
                    { kind: 'customers', title: 'ob_customers_title', add: 'ob_add_customer', rows: lines.customers },
                    { kind: 'suppliers', title: 'ob_suppliers_title', add: 'ob_add_supplier', rows: lines.suppliers },
                    { kind: 'inventory', title: 'ob_inventory_title', add: 'ob_add_item', rows: lines.inventory },
                    { kind: 'equipment', title: 'ob_equipment_title', add: 'ob_add_equipment', rows: lines.equipment },
                ]"
                v-show="canEdit || section.rows.length"
                :key="section.kind"
                class="card ob-section"
            >
                <h3 class="sub">{{ t(section.title) }}</h3>
                <p v-if="!section.rows.length" class="ob-help">{{ t('ob_section_empty') }}</p>
                <div v-for="row in section.rows" :key="row.id" class="ob-summary-row ob-line">
                    <span class="ob-line-name">
                        <template v-if="section.kind === 'customers'">{{ row.customer_name }}</template>
                        <template v-else-if="section.kind === 'suppliers'">{{ row.vendor_name }}</template>
                        <template v-else-if="section.kind === 'inventory'">{{ row.item_name }} — {{ row.qty }} {{ row.base_unit_name }}</template>
                        <template v-else>{{ row.name }} — {{ categoryLabel(row) }}</template>
                    </span>
                    <strong>{{ currency }} {{ money(section.kind === 'inventory' ? row.line_total : row.amount) }}</strong>
                    <span v-if="canEdit" class="ob-line-actions">
                        <button type="button" class="btn btn-ghost btn-sm" @click="openLine(section.kind, row)">{{ t('ob_edit') }}</button>
                        <button type="button" class="btn btn-ghost btn-sm ob-delete" :disabled="deleting" @click="askDelete(section.kind, row)">{{ t('ob_delete') }}</button>
                    </span>
                    <button
                        v-else-if="row.payments?.length"
                        type="button"
                        class="btn btn-ghost btn-sm ob-payments-btn"
                        @click="openPayments(section.kind, row)"
                    >{{ t('ob_payments_btn') }}</button>
                </div>
                <button v-if="canEdit" type="button" class="btn btn-ghost btn-sm" @click="openLine(section.kind)">+ {{ t(section.add) }}</button>
            </div>
        </template>

        <!-- ══════════════ DRAFT — the wizard ══════════════ -->
        <form v-else @submit.prevent="submit">
            <div v-if="!canManage" class="empty">{{ t('ob_admin_only') }}</div>

            <template v-else-if="windowOpen">
                <div class="form-group">
                    <label class="form-label">{{ t('ob_date_label') }}</label>
                    <input type="date" class="form-input" v-model="form.opening_date" :max="firstActivityDate || undefined" style="max-width: 220px;" />
                    <p v-if="firstActivityDate" class="ob-help ob-date-hint">{{ t('ob_date_first_activity_hint', { date: readableDate(firstActivityDate) }) }}</p>
                </div>

                <!-- Cash & Bank -->
                <div class="card ob-section">
                    <h3 class="sub">{{ t('ob_cash_bank_title') }}</h3>
                    <p class="ob-help">{{ t('ob_cash_bank_help') }}</p>
                    <div class="field-row">
                        <div class="field">
                            <label>{{ t('ob_cash_label') }}</label>
                            <input type="number" step="0.01" min="0" class="form-input inp-money" v-model="form.cash_amount" placeholder="0.00" />
                        </div>
                        <div class="field">
                            <label>{{ t('ob_bank_label') }}</label>
                            <input type="number" step="0.01" min="0" class="form-input inp-money" v-model="form.bank_amount" placeholder="0.00" />
                        </div>
                    </div>
                </div>

                <!-- Customers -->
                <div class="card ob-section">
                    <h3 class="sub">{{ t('ob_customers_title') }}</h3>
                    <p class="ob-help">{{ t('ob_customers_help') }}</p>

                    <div v-for="(row, idx) in form.customers" :key="idx" class="ob-row ob-row--party">
                        <div class="ob-row-top">
                            <ComboSelect
                                v-model="row.customer_id"
                                :options="customerList"
                                :placeholder="t('selectCustomerLbl')"
                                :creating="creatingCustomer === idx"
                                :inline="false"
                                @create="(name) => { creatingCustomer = idx; quickAdd('customer', name, customerList, 'app.customers.store', (id) => { row.customer_id = id; creatingCustomer = null; }); }"
                            />
                            <button type="button" class="ob-row-remove" @click="removeRow(form.customers, idx)" :aria-label="t('ob_remove_row')">
                                <AppIcon name="close" />
                            </button>
                        </div>
                        <input type="number" step="0.01" min="0" class="form-input inp-money ob-row-amount" v-model="row.amount" placeholder="0.00" />
                    </div>
                    <button type="button" class="btn btn-ghost btn-sm" @click="addRow(form.customers, { customer_id: null, amount: null })">
                        + {{ t('ob_add_customer') }}
                    </button>
                </div>

                <!-- Suppliers -->
                <div class="card ob-section">
                    <h3 class="sub">{{ t('ob_suppliers_title') }}</h3>
                    <p class="ob-help">{{ t('ob_suppliers_help') }}</p>

                    <div v-for="(row, idx) in form.suppliers" :key="idx" class="ob-row ob-row--party">
                        <div class="ob-row-top">
                            <ComboSelect
                                v-model="row.vendor_id"
                                :options="vendorList"
                                :placeholder="t('selectVendorLbl')"
                                :creating="creatingVendor === idx"
                                :inline="false"
                                @create="(name) => { creatingVendor = idx; quickAdd('vendor', name, vendorList, 'app.vendors.store', (id) => { row.vendor_id = id; creatingVendor = null; }); }"
                            />
                            <button type="button" class="ob-row-remove" @click="removeRow(form.suppliers, idx)" :aria-label="t('ob_remove_row')">
                                <AppIcon name="close" />
                            </button>
                        </div>
                        <input type="number" step="0.01" min="0" class="form-input inp-money ob-row-amount" v-model="row.amount" placeholder="0.00" />
                    </div>
                    <button type="button" class="btn btn-ghost btn-sm" @click="addRow(form.suppliers, { vendor_id: null, amount: null })">
                        + {{ t('ob_add_supplier') }}
                    </button>
                </div>

                <!-- Inventory -->
                <div class="card ob-section">
                    <h3 class="sub">{{ t('ob_inventory_title') }}</h3>
                    <p class="ob-help">{{ t('ob_inventory_help') }}</p>

                    <div v-for="(row, idx) in form.inventory" :key="idx" class="ob-row ob-row--inventory">
                        <div class="ob-row-top">
                            <div class="ob-item-cell">
                                <ComboSelect
                                    v-model="row.item_id"
                                    :options="itemList"
                                    :placeholder="t('selectProductLbl')"
                                    :creating="creatingItem === idx"
                                    :inline="false"
                                    @create="(name) => { creatingItem = idx; quickAdd('item', name, itemList, 'app.items.store', (id) => { row.item_id = id; creatingItem = null; delete newItemIsRawMaterial[idx]; }, { type: newItemIsRawMaterial[idx] ? 'raw_material' : 'trading' }); }"
                                />
                                <label v-if="isProduction" class="raw-material-check" @mousedown.prevent>
                                    <input type="checkbox" v-model="newItemIsRawMaterial[idx]">
                                    {{ t('newItemIsRawMaterialLbl') }}
                                </label>
                            </div>
                            <button type="button" class="ob-row-remove" @click="removeRow(form.inventory, idx)" :aria-label="t('ob_remove_row')">
                                <AppIcon name="close" />
                            </button>
                        </div>
                        <div class="ob-row-split">
                            <input type="number" step="0.01" min="0" class="form-input inp-count" v-model="row.qty" :placeholder="t('ob_qty_placeholder')" />
                            <input type="number" step="0.01" min="0" class="form-input inp-money" v-model="row.unit_price" :placeholder="t('ob_unit_cost_placeholder')" />
                        </div>
                        <div class="ob-row-linetotal">
                            <span class="ob-line-total">{{ currency }} {{ money(inventoryLineTotal(row)) }}</span>
                        </div>
                        <p v-if="packagedItem(row)" class="ob-unit-hint">
                            {{ t('ob_qty_per_base_unit', { unit: packagedItem(row).base_unit_name, pack: packagedItem(row).uom }) }}
                        </p>
                    </div>
                    <button type="button" class="btn btn-ghost btn-sm" @click="addRow(form.inventory, { item_id: null, qty: null, unit_price: null })">
                        + {{ t('ob_add_item') }}
                    </button>
                    <div class="ob-summary-row ob-summary-row--total">
                        <span>{{ t('ob_inventory_total_label') }}</span><strong>{{ currency }} {{ money(inventoryTotal) }}</strong>
                    </div>
                </div>

                <!-- Equipment -->
                <div class="card ob-section">
                    <h3 class="sub">{{ t('ob_equipment_title') }}</h3>
                    <p class="ob-help">{{ t('ob_equipment_help') }}</p>

                    <div v-for="(row, idx) in form.equipment" :key="idx" class="ob-row ob-row--equipment">
                        <input type="text" class="form-input" v-model="row.name" :placeholder="t('ob_equipment_name_placeholder')" />
                        <select class="form-select" v-model="row.category_id">
                            <option :value="null">{{ t('ob_equipment_type_placeholder') }}</option>
                            <option v-for="c in categoryList" :key="c.id" :value="c.id">
                                {{ locale === 'ar' && c.name_ar ? c.name_ar : c.name }}
                            </option>
                        </select>
                        <input type="number" step="0.01" min="0" class="form-input inp-money" v-model="row.amount" placeholder="0.00" />
                        <input type="date" class="form-input inp-date" v-model="row.date" :max="form.opening_date" :title="t('ob_equipment_date_title')" />
                        <!-- Depreciation already taken before the opening
                             date. Optional — left blank, the app works it
                             out from the purchase date and useful life. -->
                        <input type="number" step="0.01" min="0" class="form-input inp-money" v-model="row.accumulated_depreciation"
                               :placeholder="t('ob_equipment_accum_placeholder')" :title="t('ob_equipment_accum_title')" />
                        <button type="button" class="ob-row-remove" @click="removeRow(form.equipment, idx)" :aria-label="t('ob_remove_row')">
                            <AppIcon name="close" />
                        </button>
                    </div>
                    <button type="button" class="btn btn-ghost btn-sm" @click="addRow(form.equipment, { name: '', category_id: null, amount: null, date: form.opening_date, accumulated_depreciation: null })">
                        + {{ t('ob_add_equipment') }}
                    </button>
                </div>

                <!-- Every server-side problem with the submission. This
                     form previously showed none at all, so a refused
                     save looked like nothing had happened. -->
                <div v-if="formErrors.length" class="alert warning ob-errors">
                    <div v-for="message in formErrors" :key="message">{{ message }}</div>
                </div>

                <div class="ob-submit-row">
                    <button type="submit" class="btn btn-primary btn-block" :disabled="form.processing">
                        {{ t('ob_submit_button') }}
                    </button>
                    <p class="ob-submit-hint">{{ t('ob_submit_hint', { date: lastDayLabel }) }}</p>
                </div>
            </template>
        </form>

        <!-- One line of a posted opening balance, added or corrected. -->
        <transition name="fade-in">
            <div v-if="editing" class="modal-backdrop" @click.self="closeLine">
                <div class="modal-sheet ob-modal slide-up">
                    <div class="modal-sheet__handle"></div>
                    <h2 class="ob-modal__title">{{ modalTitle }}</h2>

                    <form v-if="!editing.paymentsOnly" id="ob-line-form" class="ob-modal__form" @submit.prevent="saveLine">

                    <template v-if="editing.kind === 'cash-bank'">
                        <div class="field">
                            <label>{{ t('ob_cash_label') }}</label>
                            <input type="number" step="0.01" min="0" class="form-input inp-money" v-model="lineForm.cash_amount" placeholder="0.00" />
                        </div>
                        <div class="field">
                            <label>{{ t('ob_bank_label') }}</label>
                            <input type="number" step="0.01" min="0" class="form-input inp-money" v-model="lineForm.bank_amount" placeholder="0.00" />
                        </div>
                    </template>

                    <template v-else-if="editing.kind === 'customers' || editing.kind === 'suppliers'">
                        <div class="field">
                            <label>{{ editing.kind === 'customers' ? t('ob_customer_label') : t('ob_supplier_label') }}</label>
                            <template v-if="editingPaid > 0">
                                <strong>{{ editing.kind === 'customers'
                                    ? customerList.find((c) => c.id === lineForm.customer_id)?.name
                                    : vendorList.find((v) => v.id === lineForm.vendor_id)?.name }}</strong>
                                <p class="ob-help">{{ t('ob_paid_hint', { amount: `${currency} ${money(editingPaid)}` }) }}</p>
                            </template>
                            <ComboSelect
                                v-else-if="editing.kind === 'customers'"
                                v-model="lineForm.customer_id"
                                :options="customerList"
                                :placeholder="t('selectCustomerLbl')"
                                :creating="creatingCustomer === 'modal'"
                                :inline="false"
                                @create="(name) => { creatingCustomer = 'modal'; quickAdd('customer', name, customerList, 'app.customers.store', (id) => { lineForm.customer_id = id; creatingCustomer = null; }); }"
                            />
                            <ComboSelect
                                v-else
                                v-model="lineForm.vendor_id"
                                :options="vendorList"
                                :placeholder="t('selectVendorLbl')"
                                :creating="creatingVendor === 'modal'"
                                :inline="false"
                                @create="(name) => { creatingVendor = 'modal'; quickAdd('vendor', name, vendorList, 'app.vendors.store', (id) => { lineForm.vendor_id = id; creatingVendor = null; }); }"
                            />
                        </div>
                        <div class="field">
                            <label>{{ t('amountLbl') }}</label>
                            <input type="number" step="0.01" min="0.01" class="form-input inp-money" v-model="lineForm.amount" placeholder="0.00" />
                        </div>
                    </template>

                    <template v-else-if="editing.kind === 'inventory'">
                        <div class="field">
                            <label>{{ t('itemLbl') }}</label>
                            <ComboSelect
                                v-model="lineForm.item_id"
                                :options="itemList"
                                :placeholder="t('selectProductLbl')"
                                :creating="creatingItem === 'modal'"
                                :inline="false"
                                @create="(name) => { creatingItem = 'modal'; quickAdd('item', name, itemList, 'app.items.store', (id) => { lineForm.item_id = id; creatingItem = null; }, { type: newItemIsRawMaterial.modal ? 'raw_material' : 'trading' }); }"
                            />
                            <label v-if="isProduction" class="raw-material-check" @mousedown.prevent>
                                <input type="checkbox" v-model="newItemIsRawMaterial.modal">
                                {{ t('newItemIsRawMaterialLbl') }}
                            </label>
                        </div>
                        <div class="ob-modal__pair">
                            <div class="field">
                                <label>{{ t('qtyLbl') }}</label>
                                <input type="number" step="0.01" min="0.01" class="form-input inp-count" v-model="lineForm.qty" :placeholder="t('ob_qty_placeholder')" />
                            </div>
                            <div class="field">
                                <label>{{ t('unitCostLbl') }}</label>
                                <input type="number" step="0.01" min="0.01" class="form-input inp-money" v-model="lineForm.unit_price" :placeholder="t('ob_unit_cost_placeholder')" />
                            </div>
                        </div>
                        <p v-if="lineItemPacked" class="ob-unit-hint">
                            {{ t('ob_qty_per_base_unit', { unit: lineItemPacked.base_unit_name, pack: lineItemPacked.uom }) }}
                        </p>
                        <div class="ob-row-linetotal">
                            <span class="ob-line-total">{{ currency }} {{ money(inventoryLineTotal(lineForm)) }}</span>
                        </div>
                    </template>

                    <template v-else>
                        <div class="field">
                            <label>{{ t('nameLbl') }}</label>
                            <input type="text" class="form-input" v-model="lineForm.name" :placeholder="t('ob_equipment_name_placeholder')" />
                        </div>
                        <div class="field">
                            <label>{{ t('typeLbl') }}</label>
                            <select class="form-select" v-model="lineForm.category_id">
                                <option :value="null">{{ t('ob_equipment_type_placeholder') }}</option>
                                <option v-for="c in categoryList" :key="c.id" :value="c.id">
                                    {{ locale === 'ar' && c.name_ar ? c.name_ar : c.name }}
                                </option>
                            </select>
                        </div>
                        <div class="field">
                            <label>{{ t('ob_equipment_cost_label') }}</label>
                            <input type="number" step="0.01" min="0.01" class="form-input inp-money" v-model="lineForm.amount" placeholder="0.00" />
                        </div>
                        <div class="field">
                            <label>{{ t('ob_equipment_date_title') }}</label>
                            <input type="date" class="form-input inp-date" v-model="lineForm.date" :max="header.opening_date" />
                        </div>
                        <div class="field">
                            <label>{{ t('ob_equipment_accum_placeholder') }}</label>
                            <input type="number" step="0.01" min="0" class="form-input inp-money" v-model="lineForm.accumulated_depreciation"
                                   placeholder="0.00" :title="t('ob_equipment_accum_title')" />
                        </div>
                    </template>

                    <div v-if="lineErrors.length" class="alert warning ob-errors">
                        <div v-for="message in lineErrors" :key="message">{{ message }}</div>
                    </div>
                    </form>

                    <!-- Outside the line form: its own fields and buttons
                         must not submit the line. -->
                    <EditPaymentsPanel
                        v-if="editingRow && editingRow.payments?.length"
                        :payments="editingRow.payments"
                        :total="Number(editingRow.amount)"
                        :currency="currency"
                        :direction="editing.kind === 'customers' ? 'in' : 'out'"
                        :payable-type="editing.kind === 'suppliers' ? 'expense' : null"
                        :payable-id="editingRow.id"
                        :channels="channelList"
                        :creating-channel="creatingChannel"
                        @create-channel="createChannel"
                    />

                    <p v-if="!editing.paymentsOnly" class="ob-help ob-recalc-hint">{{ t('ob_recalc_hint') }}</p>

                    <div class="ob-modal__actions">
                        <button type="button" class="btn btn-ghost" :disabled="lineForm.processing" @click="closeLine">
                            {{ editing.paymentsOnly ? t('feedback_close') : t('cancelBtn') }}
                        </button>
                        <button v-if="!editing.paymentsOnly" type="submit" form="ob-line-form" class="btn btn-primary" :disabled="lineForm.processing">
                            {{ lineForm.processing ? t('ob_saving') : t('ob_save') }}
                        </button>
                    </div>
                </div>
            </div>
        </transition>

        <ConfirmDialog
            v-model:open="showDelete"
            :title="t('ob_delete_confirm_title')"
            :message="t('ob_delete_confirm_message')"
            :confirm-label="t('ob_delete')"
            :cancel-label="t('cancelBtn')"
            danger
            @confirm="doDelete"
        />
    </AppLayout>
</template>

<style scoped>
.ob-subtitle { color: var(--color-text-muted); font-size: 13.5px; margin: -12px 0 18px; }
.ob-section { margin-bottom: 16px; }
.ob-help { font-size: 12.5px; color: var(--color-text-muted); margin: -4px 0 12px; }
.ob-unit-hint { flex-basis: 100%; margin: 0; font-size: 12px; color: var(--color-text-muted); }

/* Default: stacked layout (name/product on its own full-width row,
   amount — or qty + cost — on the row below). This is what fixes the
   cramped mobile look for Customers, Suppliers and Inventory. */
.ob-row {
    display: flex;
    flex-direction: column;
    gap: 8px;
    margin-bottom: 14px;
    padding-bottom: 12px;
    border-bottom: 1px solid var(--color-border);
}
.ob-row:last-of-type { border-bottom: none; margin-bottom: 10px; }

/* Top line: the select (customer / vendor / product) + remove button.
   The select is the only flexible item, so it takes the full row width. */
.ob-row-top {
    display: flex;
    align-items: center;
    gap: 10px;
}
.ob-row-top > :first-child { flex: 1 1 auto; min-width: 0; }

.ob-item-cell { display: flex; flex-direction: column; gap: 2px; flex: 1 1 auto; min-width: 0; }
.raw-material-check {
    display: flex; align-items: center; gap: 4px;
    font-size: 11.5px; color: var(--color-text-secondary);
    white-space: nowrap;
}
.raw-material-check input[type="checkbox"] {
    margin: 0 !important; padding: 0; width: 14px; height: 14px; flex-shrink: 0;
}

/* Customers / suppliers: amount field gets its own full-width row */
.ob-row-amount { width: 100%; }

/* Inventory: quantity + cost per unit share the second row equally */
.ob-row-split {
    display: flex;
    gap: 10px;
}
.ob-row-split > * { flex: 1 1 50%; min-width: 0; width: auto; }

.ob-row-linetotal {
    display: flex;
    justify-content: flex-end;
}
.ob-line-total { font-weight: 600; color: var(--color-primary-dark); font-size: 13px; }

/* Equipment keeps its original single-line, wrapping layout —
   not part of this request, left as-is. */
.ob-errors { flex-direction: column; gap: 4px; }
.ob-row--equipment {
    flex-direction: row;
    flex-wrap: wrap;
    align-items: center;
    border-bottom: none;
    padding-bottom: 0;
}
.ob-row--equipment .form-input { flex: 1 1 160px; }
.ob-row--equipment .form-select { flex: 1 1 140px; }
.ob-row--equipment .inp-date { width: 150px; flex-shrink: 0; }

/* On wider screens there's room to go back to a single tidy line,
   so the desktop admin view stays compact instead of stretching tall. */
@media (min-width: 640px) {
    .ob-row--party {
        flex-direction: row;
        align-items: center;
        border-bottom: none;
        padding-bottom: 0;
    }
    .ob-row--party .ob-row-top { flex: 1 1 auto; min-width: 0; }
    .ob-row--party .ob-row-amount { width: 130px; flex-shrink: 0; }

    .ob-row--inventory {
        flex-direction: row;
        flex-wrap: wrap;
        align-items: center;
        border-bottom: none;
        padding-bottom: 0;
    }
    .ob-row--inventory .ob-row-top { flex: 1 1 auto; min-width: 0; }
    .ob-row--inventory .ob-row-split { flex-shrink: 0; }
    .ob-row--inventory .ob-row-split .inp-count { width: 90px; }
    .ob-row--inventory .ob-row-split .inp-money { width: 130px; }
    .ob-row--inventory .ob-row-linetotal { width: 110px; flex-shrink: 0; justify-content: flex-end; }
}

.ob-row-remove {
    flex-shrink: 0;
    width: 28px; height: 28px;
    border-radius: 50%;
    border: none;
    background: var(--color-surface-alt);
    color: var(--color-text-muted);
    display: flex; align-items: center; justify-content: center;
    cursor: pointer;
}
.ob-row-remove:hover { background: var(--color-danger); color: #fff; }
.ob-row-remove svg { width: 12px; height: 12px; }

.ob-summary-row {
    display: flex; justify-content: space-between; align-items: center;
    padding: 8px 0;
    border-bottom: 1px solid var(--color-border);
    font-size: 13.5px;
}
.ob-summary-row:last-child { border-bottom: none; }
.ob-summary-row--total { border-top: 2px solid var(--color-border); margin-top: 4px; font-weight: 600; color: var(--color-primary-dark); }

.ob-submit-row { margin: 24px 0 40px; }
.ob-submit-hint { text-align: center; font-size: 12px; color: var(--color-text-muted); margin-top: 8px; }

.ob-posted-banner {
    display: flex; align-items: center; gap: 10px;
    padding: 14px 16px; margin-bottom: 16px;
    color: var(--color-primary-dark);
    font-size: 13.5px;
}
.ob-posted-banner svg { width: 20px; height: 20px; flex-shrink: 0; }

.ob-window { padding: 12px 16px; margin-bottom: 16px; font-size: 13px; color: var(--color-text-secondary); }
.ob-window--closed { color: var(--color-danger); }
.ob-date-hint { margin: 6px 0 0; }
.ob-section-head { display: flex; align-items: center; justify-content: space-between; gap: 8px; }
.ob-line { flex-wrap: wrap; gap: 4px 12px; }
.ob-line-name { flex: 1 1 160px; min-width: 0; overflow-wrap: anywhere; }
.ob-line-actions { display: flex; gap: 4px; flex-shrink: 0; }
.ob-delete { color: var(--color-danger); }
.ob-modal { max-height: 90vh; overflow-y: auto; display: flex; flex-direction: column; gap: 12px; }
.ob-modal__form { display: flex; flex-direction: column; gap: 12px; }
.ob-modal .field { display: flex; flex-direction: column; gap: 6px; flex: none; }
/* The app-wide .field grows to 200px in a flex row; in this column
   it would push every field 200px apart. */
.ob-modal__pair { display: flex; gap: 10px; }
.ob-modal__pair .field { flex: 1 1 0; min-width: 0; }
.ob-modal__pair .field input { min-width: 0; }
.ob-modal__title { font-size: 16px; margin: 0; }
.ob-modal__actions { display: flex; justify-content: flex-end; gap: 8px; }
.ob-recalc-hint { margin: 0; }
</style>
