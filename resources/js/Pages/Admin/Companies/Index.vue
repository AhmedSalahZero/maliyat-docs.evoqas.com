<script setup>
// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — Admin/Companies/Index.vue
//  Location: resources/js/Pages/Admin/Companies/Index.vue
//
//  Every company on the platform, for the super_admin. Props from
//  App\Http\Controllers\Admin\CompanyController::index() — a
//  standard Laravel paginator serialized by Inertia as
//  { data, links, ... }.
//
//  "Add company" creates the Company AND its first company_admin
//  user in one submit (CompanyController::store /
//  StoreCompanyRequest) — that's the whole onboarding flow for a
//  company that didn't come through public self-signup.
// ══════════════════════════════════════════════════════════════════

import { ref } from 'vue';
import { Head, Link, useForm, router } from '@inertiajs/vue3';
import AdminLayout from '@/Layouts/AdminLayout.vue';

const props = defineProps({
    companies: { type: Object, required: true }, // Laravel paginator: { data, links, ... }
});

const showAddSheet = ref(false);

// A text selection that starts inside a sheet and ends on the dark background
// must not count as a click on the background (it would close the sheet and
// throw away what was typed).
const pressedOnBackdrop = ref(false);

// ── Delete company ───────────────────────────────────────────────
// A plain confirm() isn't enough for something this destructive
// (wipes the company's entire financial history, with no undo), so
// the admin must type the company's exact name before the button
// unlocks — same pattern as GitHub's "delete repo", etc.
const deleteTarget = ref(null); // the company object, or null when the sheet is closed
const deleteConfirmText = ref('');
const deleteForm = useForm({});

// Laravel's pagination links come as e.g. "&laquo; Previous" / "Next
// &raquo;" — decoding just these two known-safe arrow entities lets
// us render the label as plain (auto-escaped) text instead of
// v-html, which is unsafe by default (see QA audit L-1).
function paginationLabel(label) {
    return label.replace(/&laquo;/g, '«').replace(/&raquo;/g, '»');
}

function openDeleteSheet(company) {
    deleteTarget.value = company;
    deleteConfirmText.value = '';
}

function closeDeleteSheet() {
    deleteTarget.value = null;
    deleteConfirmText.value = '';
}

function confirmDelete() {
    // Enter can be pressed again while the first request is still running;
    // a second delete of the same company would come back as a 404 page.
    if (!deleteTarget.value || deleteForm.processing || deleteConfirmText.value !== deleteTarget.value.name) return;

    deleteForm.delete(route('admin.companies.destroy', deleteTarget.value.id), {
        preserveScroll: true,
        onSuccess: () => closeDeleteSheet(),
    });
}

// ── Company users popup ──────────────────────────────────────────
// The users come with each company row (CompanyController::index), so
// opening the popup needs no extra request.
const usersTarget = ref(null); // the company object, or null when the popup is closed

function roleLabel(role) {
    return role === 'company_admin' ? 'Admin' : 'Employee';
}

const form = useForm({
    name: '',
    name_ar: '',
    currency: 'EGP',
    admin_name: '',
    admin_email: '',
    admin_password: '',
    admin_password_confirmation: '',
});

function openAddSheet() {
    form.reset();
    form.clearErrors();
    showAddSheet.value = true;
}

function submit() {
    form.post(route('admin.companies.store'), {
        preserveScroll: true,
        onSuccess: () => { showAddSheet.value = false; },
    });
}

// ── Trial end date ───────────────────────────────────────────────
// CompanyController::updateTrial. A date is the last full day the
// company can sign in; "unlimited" clears the date (a paying company).
const trialTarget = ref(null);

function daysLeftLabel(company) {
    const days = company.trial_days_left;
    if (days === 0) return company.trial_ends_time ? `Ends today at ${company.trial_ends_time}` : 'Last day today';
    if (days === 1) return '1 day left';
    return `${days} days left`;
}

// A self-signup trial ends at the hour it started, not at midnight.
function endsOn(company) {
    return company.trial_ends_time ? `${company.trial_ends_at} ${company.trial_ends_time}` : company.trial_ends_at;
}
const trialForm = useForm({ trial_ends_at: '', unlimited: false });

function todayLocal() {
    const d = new Date();
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

function openTrialSheet(company) {
    trialTarget.value = company;
    trialForm.clearErrors();
    trialForm.unlimited = company.trial_ends_at === null;
    trialForm.trial_ends_at = company.trial_ends_at && !company.trial_lapsed ? company.trial_ends_at : '';
}

function closeTrialSheet() {
    trialTarget.value = null;
}

function submitTrial() {
    if (!trialTarget.value || trialForm.processing) return;

    trialForm
        .transform((data) => (data.unlimited ? { unlimited: true } : { unlimited: false, trial_ends_at: data.trial_ends_at }))
        .patch(route('admin.companies.trial', trialTarget.value.id), {
            preserveScroll: true,
            onSuccess: () => closeTrialSheet(),
        });
}

function toggleActive(company) {
    if (!confirm(company.is_active ? `Deactivate ${company.name}?` : `Reactivate ${company.name}?`)) return;
    router.patch(route('admin.companies.toggle-active', company.id), {}, { preserveScroll: true });
}
</script>

<template>
    <Head title="Companies" />

    <AdminLayout title="Companies">
        <div class="adm-companies">
            <div class="adm-companies__header">
                <div>
                    <h1 class="adm-companies__title">Companies</h1>
                    <p class="adm-companies__sub">{{ props.companies.total ?? props.companies.data.length }} on the platform</p>
                </div>
                <button type="button" class="btn btn-primary" @click="openAddSheet">+ Add company</button>
            </div>

            <div class="report-table-wrap card">
                <table class="report-table">
                    <thead>
                        <tr>
                            <th>Company</th>
                            <th>Currency</th>
                            <th class="num">Users</th>
                            <th>Created</th>
                            <th>Subscription ends</th>
                            <th>Status</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="company in props.companies.data" :key="company.id">
                            <td>
                                <div class="adm-companies__name">{{ company.name }}</div>
                                <div v-if="company.name_ar" class="adm-companies__name-ar">{{ company.name_ar }}</div>
                            </td>
                            <td>{{ company.currency }}</td>
                            <td class="num">{{ company.users_count }}</td>
                            <td>{{ company.created_at }}</td>
                            <td>
                                <span v-if="company.trial_ends_at === null" class="badge ok">No end date</span>
                                <template v-else>
                                    <span>{{ endsOn(company) }}</span>
                                    <span v-if="company.trial_lapsed" class="badge warn adm-companies__lapsed">Ended</span>
                                    <div v-else class="adm-companies__days-left" :class="{ 'adm-companies__days-left--soon': company.trial_days_left <= 7 }">
                                        {{ daysLeftLabel(company) }}
                                    </div>
                                </template>
                            </td>
                            <td>
                                <span class="badge" :class="company.is_active ? 'ok' : 'warn'">
                                    {{ company.is_active ? 'Active' : 'Inactive' }}
                                </span>
                            </td>
                            <td>
                                <div style="display: flex; gap: 6px; justify-content: flex-end;">
                                    <button type="button" class="btn btn-ghost btn-sm" @click="usersTarget = company">
                                        Users
                                    </button>
                                    <button type="button" class="btn btn-ghost btn-sm" @click="openTrialSheet(company)">
                                        Subscription
                                    </button>
                                    <button type="button" class="btn btn-ghost btn-sm" @click="toggleActive(company)">
                                        {{ company.is_active ? 'Deactivate' : 'Reactivate' }}
                                    </button>
                                    <button type="button" class="btn btn-ghost btn-sm adm-companies__delete-btn" @click="openDeleteSheet(company)">
                                        Delete
                                    </button>
                                </div>
                            </td>
                        </tr>
                        <tr v-if="props.companies.data.length === 0">
                            <td colspan="7" class="adm-companies__empty">No companies yet.</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div v-if="props.companies.links?.length > 3" class="adm-companies__pager">
                <template v-for="(link, i) in props.companies.links" :key="i">
                    <Link
                        v-if="link.url"
                        :href="link.url"
                        class="adm-companies__page-link"
                        :class="{ 'adm-companies__page-link--active': link.active }"
                        preserve-scroll
                    >{{ paginationLabel(link.label) }}</Link>
                    <span v-else class="adm-companies__page-link adm-companies__page-link--disabled">{{ paginationLabel(link.label) }}</span>
                </template>
            </div>
        </div>

        <!-- ── Add company sheet ────────────────────────────────── -->
        <transition name="fade-in">
            <div v-if="showAddSheet" class="modal-backdrop" @mousedown="pressedOnBackdrop = $event.target === $event.currentTarget" @click.self="pressedOnBackdrop && (showAddSheet = false)">
                <div class="modal-sheet slide-up adm-companies__sheet">
                    <div class="modal-sheet__handle"></div>
                    <h2 class="adm-companies__sheet-title">Add company</h2>

                    <form @submit.prevent="submit">
                        <div class="form-group">
                            <label class="form-label">Company name</label>
                            <input v-model="form.name" type="text" class="form-input" required>
                            <div v-if="form.errors.name" class="form-error">{{ form.errors.name }}</div>
                        </div>

                        <div class="form-group">
                            <label class="form-label">Company name (Arabic) — optional</label>
                            <input v-model="form.name_ar" type="text" class="form-input" dir="rtl">
                            <div v-if="form.errors.name_ar" class="form-error">{{ form.errors.name_ar }}</div>
                        </div>

                        <div class="form-group">
                            <label class="form-label">Currency</label>
                            <input v-model="form.currency" type="text" class="form-input" maxlength="8">
                            <div v-if="form.errors.currency" class="form-error">{{ form.errors.currency }}</div>
                        </div>

                        <hr class="divider">

                        <div class="form-group">
                            <label class="form-label">Admin name</label>
                            <input v-model="form.admin_name" type="text" class="form-input" required>
                            <div v-if="form.errors.admin_name" class="form-error">{{ form.errors.admin_name }}</div>
                        </div>

                        <div class="form-group">
                            <label class="form-label">Admin email</label>
                            <input v-model="form.admin_email" type="email" class="form-input" required>
                            <div v-if="form.errors.admin_email" class="form-error">{{ form.errors.admin_email }}</div>
                        </div>

                        <div class="form-group">
                            <label class="form-label">Admin password</label>
                            <input v-model="form.admin_password" type="password" class="form-input" required>
                            <div v-if="form.errors.admin_password" class="form-error">{{ form.errors.admin_password }}</div>
                        </div>

                        <div class="form-group">
                            <label class="form-label">Confirm password</label>
                            <input v-model="form.admin_password_confirmation" type="password" class="form-input" required>
                        </div>

                        <div class="submit-row" style="display: flex; gap: 10px;">
                            <button type="button" class="btn btn-ghost" @click="showAddSheet = false">Cancel</button>
                            <button type="submit" class="btn btn-primary btn-block" :disabled="form.processing">
                                {{ form.processing ? 'Creating…' : 'Create company' }}
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </transition>

        <!-- ── Subscription (trial_ends_at) sheet ────────────────────── -->
        <transition name="fade-in">
            <div v-if="trialTarget" class="modal-backdrop" @mousedown="pressedOnBackdrop = $event.target === $event.currentTarget" @click.self="pressedOnBackdrop && closeTrialSheet()">
                <div class="modal-sheet slide-up adm-companies__sheet">
                    <div class="modal-sheet__handle"></div>
                    <h2 class="adm-companies__sheet-title">Subscription for {{ trialTarget.name }}</h2>

                    <p class="adm-companies__hint">
                        <template v-if="trialTarget.trial_ends_at === null">This company has no end date.</template>
                        <template v-else-if="trialTarget.trial_lapsed">The subscription ended on {{ endsOn(trialTarget) }}. Its users can't sign in.</template>
                        <template v-else>The subscription ends on {{ endsOn(trialTarget) }}.</template>
                    </p>

                    <form @submit.prevent="submitTrial">
                        <label class="adm-companies__check">
                            <input v-model="trialForm.unlimited" type="checkbox">
                            No end date (paid)
                        </label>

                        <div v-if="!trialForm.unlimited" class="form-group">
                            <label class="form-label">Last day of the subscription</label>
                            <input v-model="trialForm.trial_ends_at" type="date" class="form-input" :min="todayLocal()" max="2037-12-31" required>
                            <div v-if="trialForm.errors.trial_ends_at" class="form-error">{{ trialForm.errors.trial_ends_at }}</div>
                        </div>

                        <p v-if="!trialTarget.is_active" class="adm-companies__hint adm-companies__hint--warn">
                            This company is deactivated. Its users can sign in again only after you reactivate it.
                        </p>

                        <div class="submit-row" style="display: flex; gap: 10px;">
                            <button type="button" class="btn btn-ghost" @click="closeTrialSheet">Cancel</button>
                            <button type="submit" class="btn btn-primary btn-block" :disabled="trialForm.processing">
                                {{ trialForm.processing ? 'Saving…' : 'Save' }}
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </transition>

        <!-- ── Company users popup ──────────────────────────────── -->
        <transition name="fade-in">
            <div v-if="usersTarget" class="modal-backdrop" @mousedown="pressedOnBackdrop = $event.target === $event.currentTarget" @click.self="pressedOnBackdrop && (usersTarget = null)">
                <div class="modal-sheet slide-up adm-companies__sheet adm-companies__sheet--wide">
                    <div class="modal-sheet__handle"></div>
                    <h2 class="adm-companies__sheet-title">
                        {{ usersTarget.name }} — Users ({{ usersTarget.users.length }})
                    </h2>

                    <div class="report-table-wrap">
                        <table class="report-table">
                            <thead>
                                <tr>
                                    <th>Name</th>
                                    <th>Email</th>
                                    <th>Phone</th>
                                    <th>Role</th>
                                    <th>Last login</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="user in usersTarget.users" :key="user.id">
                                    <td class="adm-companies__name">{{ user.name }}</td>
                                    <td>{{ user.email }}</td>
                                    <td>{{ user.phone || '—' }}</td>
                                    <td>{{ roleLabel(user.role) }}</td>
                                    <td>{{ user.last_login_at || 'Never' }}</td>
                                    <td>
                                        <span class="badge" :class="user.is_active ? 'ok' : 'warn'">
                                            {{ user.is_active ? 'Active' : 'Inactive' }}
                                        </span>
                                    </td>
                                </tr>
                                <tr v-if="usersTarget.users.length === 0">
                                    <td colspan="6" class="adm-companies__empty">No users in this company.</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <div class="submit-row" style="display: flex; gap: 10px; margin-top: 14px;">
                        <button type="button" class="btn btn-ghost btn-block" @click="usersTarget = null">Close</button>
                    </div>
                </div>
            </div>
        </transition>

        <!-- ── Delete company sheet ─────────────────────────────── -->
        <transition name="fade-in">
            <div v-if="deleteTarget" class="modal-backdrop" @mousedown="pressedOnBackdrop = $event.target === $event.currentTarget" @click.self="pressedOnBackdrop && closeDeleteSheet()">
                <div class="modal-sheet slide-up adm-companies__sheet">
                    <div class="modal-sheet__handle"></div>
                    <h2 class="adm-companies__sheet-title" style="color: var(--color-danger);">
                        Delete "{{ deleteTarget.name }}"
                    </h2>

                    <p style="font-size: 13.5px; color: var(--color-text-secondary); line-height: 1.6; margin-bottom: 14px;">
                        This permanently deletes <strong>{{ deleteTarget.name }}</strong> and everything in
                        it — every sale, expense, inventory purchase, equipment purchase, custody, payment,
                        installment, the entire chart of accounts and general ledger, and its
                        {{ deleteTarget.users_count }} user account{{ deleteTarget.users_count === 1 ? '' : 's' }}.
                        This cannot be undone.
                    </p>

                    <div class="form-group">
                        <label class="form-label">
                            Type <strong>{{ deleteTarget.name }}</strong> to confirm
                        </label>
                        <input
                            v-model="deleteConfirmText"
                            type="text"
                            class="form-input"
                            autocomplete="off"
                            @keyup.enter="confirmDelete"
                        >
                    </div>

                    <div class="submit-row" style="display: flex; gap: 10px; margin-top: 6px;">
                        <button type="button" class="btn btn-ghost" @click="closeDeleteSheet">Cancel</button>
                        <button
                            type="button"
                            class="btn btn-danger btn-block"
                            :disabled="deleteConfirmText !== deleteTarget.name || deleteForm.processing"
                            @click="confirmDelete"
                        >
                            {{ deleteForm.processing ? 'Deleting…' : 'Permanently delete' }}
                        </button>
                    </div>
                </div>
            </div>
        </transition>
    </AdminLayout>
</template>

<style scoped>
.adm-companies {
    max-width: 1000px;
    margin: 0 auto;
    padding: 32px 20px 48px;
}

.adm-companies__header {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 16px;
    flex-wrap: wrap;
    margin-bottom: 20px;
}

.adm-companies__title {
    font-family: var(--font-heading);
    font-size: 22px;
    font-weight: 700;
    color: var(--color-text-primary);
    margin: 0 0 4px;
}

.adm-companies__sub { font-size: 13.5px; color: var(--color-text-muted); margin: 0; }

.adm-companies__name { font-weight: 600; color: var(--color-text-primary); }
.adm-companies__name-ar { font-size: 12px; color: var(--color-text-muted); }

.adm-companies__empty { text-align: center; color: var(--color-text-muted); padding: 32px !important; }

.adm-companies__pager { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 16px; }

.adm-companies__page-link {
    min-width: 34px;
    text-align: center;
    padding: 6px 10px;
    border-radius: var(--radius-md);
    font-size: 13px;
    text-decoration: none;
    color: var(--color-text-secondary);
    border: 1px solid var(--color-border);
}

.adm-companies__page-link--active { background: var(--color-primary); color: #fff; border-color: var(--color-primary); }
.adm-companies__page-link--disabled { opacity: 0.4; }

.adm-companies__sheet { max-width: 460px; margin: 0 auto; max-height: 88vh; overflow-y: auto; }
.adm-companies__sheet--wide { max-width: 820px; }
.adm-companies__lapsed { margin-inline-start: 6px; }
.adm-companies__days-left { font-size: 12.5px; color: var(--color-text-secondary); margin-top: 2px; }
.adm-companies__days-left--soon { color: var(--color-danger); }
.adm-companies__hint { font-size: 13.5px; color: var(--color-text-secondary); line-height: 1.6; margin: 0 0 14px; }
.adm-companies__hint--warn { color: var(--color-danger); }
.adm-companies__check { display: flex; align-items: center; gap: 8px; font-size: 14px; margin-bottom: 14px; cursor: pointer; }
.adm-companies__sheet-title { font-family: var(--font-heading); font-size: 17px; font-weight: 700; margin-bottom: 14px; }
</style>
