<script setup>
// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — InternalTransfers/Index.vue
//  Location: resources/js/Pages/App/InternalTransfers/Index.vue
//
//  Internal Money Transfer / تحويل داخلي للنقدية — move money between
//  the safe, the bank and the electronic wallet.
//
//  A selector for the kind of transfer, an amount and a date. The
//  amount may not be more than what the place it is taken from
//  holds: the screen shows that figure as a hint, and the server
//  checks it again (InternalTransferService) so two people saving at
//  the same moment cannot both spend it.
//
//  A wrong transfer is deleted and entered again; there is no edit,
//  so the history always shows what really happened.
// ══════════════════════════════════════════════════════════════════

import { computed, ref } from 'vue';
import { Head, useForm, Link, router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import FormInstructions from '@/Components/App/FormInstructions.vue';
import ConfirmDialog from '@/Components/App/ConfirmDialog.vue';
import { useAppTranslations } from '@/composables/useAppTranslations';
import { useMoneyFormat } from '@/composables/useMoneyFormat';
import { todayIso } from '@/Utils/date';
import { usePermissions } from '@/composables/usePermissions';

const props = defineProps({
    balances:  { type: Object, required: true },
    transfers: { type: Object, required: true },
});

const { t } = useAppTranslations();
const { canDelete } = usePermissions();
const { currency, money } = useMoneyFormat();

// type → the place the money leaves. Mirrors InternalTransfer::TYPES
// on the server, which still re-checks everything.
const TYPES = [
    { value: 'bank_to_cash',   from: 'bank' },
    { value: 'cash_to_bank',   from: 'cash' },
    { value: 'bank_to_wallet', from: 'bank' },
    { value: 'wallet_to_bank', from: 'wallet' },
    { value: 'cash_to_wallet', from: 'cash' },
    { value: 'wallet_to_cash', from: 'wallet' },
];

const form = useForm({
    type: 'bank_to_cash',
    amount: null,
    date: todayIso(),
    note: '',
});

const source = computed(() => TYPES.find((x) => x.value === form.type)?.from ?? 'bank');
const available = computed(() => Number(props.balances?.[source.value] ?? 0));

const placeRows = computed(() => ['cash', 'bank', 'wallet'].map((key) => ({
    key,
    label: t(`transfer_place_${key}`),
    amount: Number(props.balances?.[key] ?? 0),
})));

function paginationLabel(label) {
    return label.replace(/&laquo;/g, '«').replace(/&raquo;/g, '»');
}

const recordedLine = ref('');

function submit() {
    recordedLine.value = `${t(`transfer_type_${form.type}`)} — ${currency.value} ${money(form.amount)}`;
    form.post(route('app.internal-transfers.store'), {
        preserveScroll: true,
        onSuccess: () => {
            form.amount = null;
            form.note = '';
        },
    });
}

const confirmDialog = ref({ open: false, title: '', message: '', danger: false, action: null });

function confirmDelete(row) {
    confirmDialog.value = {
        open: true,
        title: t('deleteBtn'),
        message: t('deleteConfirmSimple'),
        danger: true,
        action: () => router.delete(route('app.internal-transfers.destroy', row.id), { preserveScroll: true }),
    };
}
</script>

<template>
    <Head :title="t('action_transfer_title')" />

    <AppLayout>
        <div class="page-header">
            <h1>{{ t('action_transfer_title') }}</h1>
        </div>

        <FormInstructions
            form-key="internal_transfer"
            :steps="['howto_transfer_1', 'howto_transfer_2', 'howto_transfer_3']"
            tip-key="howto_transfer_tip"
        />

        <div class="card card--pending">
            <h3 class="sub" style="margin-top: 0;">{{ t('transfer_balances_title') }}</h3>
            <div class="balance-row">
                <div v-for="row in placeRows" :key="row.key" class="balance-box">
                    <div class="meta">{{ row.label }}</div>
                    <div class="who">{{ currency }} {{ money(row.amount) }}</div>
                </div>
            </div>

            <div class="field-row" style="margin-top: 14px;">
                <div class="field" style="flex: 1 1 100%;">
                    <label>{{ t('transfer_type_lbl') }}</label>
                    <select v-model="form.type">
                        <option v-for="opt in TYPES" :key="opt.value" :value="opt.value">{{ t(`transfer_type_${opt.value}`) }}</option>
                    </select>
                </div>
            </div>
            <div v-if="form.errors.type" class="form-error">{{ form.errors.type }}</div>

            <div class="field-row" style="margin-top: 14px;">
                <div class="field">
                    <label>{{ t('amountLbl') }} ({{ currency }})</label>
                    <input v-model.number="form.amount" type="number" step="0.01" min="0">
                </div>
                <div class="field">
                    <label>{{ t('dateLbl') }}</label>
                    <input v-model="form.date" type="date" :max="todayIso()" class="inp-date" style="width: 15rem;">
                </div>
            </div>
            <div class="meta" style="margin-top: 6px;">
                {{ t('transfer_available_hint', { place: t(`transfer_place_${source}`), amount: `${currency} ${money(available)}` }) }}
            </div>
            <div v-if="form.errors.amount" class="form-error">{{ form.errors.amount }}</div>
            <div v-if="form.errors.date" class="form-error">{{ form.errors.date }}</div>

            <div class="field-row" style="margin-top: 14px;">
                <div class="field" style="flex: 1 1 100%;">
                    <label>{{ t('noteLbl') }}</label>
                    <input v-model="form.note" type="text" maxlength="255" :placeholder="t('transfer_noteHint')">
                </div>
            </div>

            <div class="submit-row" style="display: flex; gap: 10px;">
                <button type="button" :disabled="form.processing" @click="submit">{{ t('transfer_btn') }}</button>
            </div>
            <div v-if="form.recentlySuccessful && recordedLine" class="status-line">
                {{ recordedLine }} {{ t('recordedNote') }}
            </div>
        </div>

        <h3 class="sub">{{ t('transfer_history_title') }}</h3>
        <div v-if="props.transfers.data.length === 0" class="empty">{{ t('transfer_none_yet') }}</div>
        <div v-else class="settle-list">
            <div v-for="row in props.transfers.data" :key="row.id" class="settle-item">
                <div class="settle-top">
                    <div>
                        <div class="who">{{ t(`transfer_type_${row.type}`) }}</div>
                        <div class="meta">{{ currency }} {{ money(row.amount) }} · {{ row.date }}</div>
                        <div v-if="row.note" class="meta">{{ row.note }}</div>
                    </div>
                    <div>
                        <button v-if="canDelete" type="button" class="btn btn-ghost btn-sm" style="color: var(--color-danger);" @click="confirmDelete(row)">{{ t('deleteBtn') }}</button>
                    </div>
                </div>
            </div>
        </div>

        <div v-if="props.transfers.links?.length > 3" style="display: flex; flex-wrap: wrap; gap: 6px; margin-top: 16px;">
            <template v-for="(link, i) in props.transfers.links" :key="i">
                <Link v-if="link.url" :href="link.url" class="btn btn-ghost btn-sm" :class="{ 'btn-primary': link.active }" preserve-scroll>{{ paginationLabel(link.label) }}</Link>
            </template>
        </div>

        <ConfirmDialog
            v-model:open="confirmDialog.open"
            :title="confirmDialog.title"
            :message="confirmDialog.message"
            :danger="confirmDialog.danger"
            @confirm="confirmDialog.action?.()"
        />
    </AppLayout>
</template>

<style scoped>
.settle-top > div:last-child { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }

.balance-row { display: flex; gap: 10px; flex-wrap: wrap; }
.balance-box {
    flex: 1 1 9rem;
    padding: 10px 14px;
    border: 1px solid var(--color-border);
    border-radius: var(--radius-md);
    background: var(--color-surface);
}
</style>
