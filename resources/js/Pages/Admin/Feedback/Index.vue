<script setup>
// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — Admin/Feedback/Index.vue
//  Location: resources/js/Pages/Admin/Feedback/Index.vue
//
//  The super admin's inbox for Questions & Recommendations. Each
//  message shows who sent it (company, name, email, mobile), what
//  they wrote, its status and a box for a reply. The status follows
//  the reply: New until a reply is sent, then Done (set by the
//  server). A sent reply shows as text with Read / Not read yet and
//  an Edit reply button. It appears in the sender's "My messages"
//  list and puts a dot on their top-bar button until they read it.
//
//  Props from App\Http\Controllers\Admin\FeedbackController::index().
// ══════════════════════════════════════════════════════════════════

import { nextTick, reactive, ref, watch } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AdminLayout from '@/Layouts/AdminLayout.vue';

const props = defineProps({
    rows:    { type: Object, required: true }, // paginator
    counts:  { type: Object, required: true },
    filters: { type: Object, required: true },
});

const STATUSES = [
    { value: 'new',  label: 'New' },
    { value: 'done', label: 'Done' },
];

const status = ref(props.filters.status ?? '');
const q      = ref(props.filters.q ?? '');

// One reply draft per message, and which sent replies are open for editing.
const drafts  = reactive({});
const saving  = reactive({});
const editing = reactive({});

function draftFor(row) {
    return drafts[row.id] ?? row.reply ?? '';
}

function showEditor(row) {
    return !row.reply || editing[row.id];
}

function startEdit(row) {
    drafts[row.id]  = row.reply ?? '';
    editing[row.id] = true;
    nextTick(() => document.getElementById(`fb-reply-${row.id}`)?.focus());
}

function cancelEdit(row) {
    delete drafts[row.id];
    delete editing[row.id];
    nextTick(() => document.getElementById(`fb-edit-${row.id}`)?.focus());
}

function paginationLabel(label) {
    return label.replace(/&laquo;/g, '«').replace(/&raquo;/g, '»');
}

function apply() {
    router.get(route('admin.feedback.index'), {
        status: status.value || undefined,
        q: q.value || undefined,
    }, { preserveScroll: true, preserveState: true, replace: true });
}

let searchTimer = null;
watch(q, () => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(apply, 350);
});

function pick(value) {
    status.value = status.value === value ? '' : value;
    apply();
}

function canSend(row) {
    const text = draftFor(row).trim();
    // Sending the reply already sent would change nothing.
    return !saving[row.id] && text !== '' && text !== (row.reply ?? '');
}

function send(row) {
    if (!canSend(row)) return;
    saving[row.id] = true;
    router.patch(route('admin.feedback.update', row.id), {
        admin_reply: draftFor(row),
    }, {
        preserveScroll: true,
        // Keeps what was typed in the other messages, and in this one
        // when the send fails.
        preserveState: true,
        onSuccess: () => { delete drafts[row.id]; delete editing[row.id]; },
        onFinish: () => { saving[row.id] = false; },
    });
}

function badgeClass(s) {
    return { new: 'warn', done: 'ok' }[s] ?? 'neutral';
}

function statusLabel(s) {
    return STATUSES.find((x) => x.value === s)?.label ?? s;
}
</script>

<template>
    <Head title="Questions & Recommendations" />

    <AdminLayout title="Questions & Recommendations">
        <div class="adm-fb">
            <div class="adm-fb__header">
                <h1 class="adm-fb__title">Questions &amp; Recommendations</h1>
                <p class="adm-fb__sub">What users sent from the top bar. Reply here and they see it in the app.</p>
            </div>

            <div class="adm-fb__stats">
                <button
                    v-for="s in STATUSES"
                    :key="s.value"
                    type="button"
                    class="adm-fb__stat"
                    :class="{ 'adm-fb__stat--active': status === s.value }"
                    @click="pick(s.value)"
                >
                    <span class="adm-fb__stat-value">{{ props.counts[s.value] }}</span>
                    <span class="adm-fb__stat-label">{{ s.label }}</span>
                </button>
            </div>

            <div class="card adm-fb__filters">
                <label class="form-label" for="fb-q">Search</label>
                <input id="fb-q" v-model="q" type="search" class="form-input" placeholder="Company, person, email or words in the message">
            </div>

            <div v-if="props.rows.data.length === 0" class="card adm-fb__empty">No messages here.</div>

            <div v-for="row in props.rows.data" :key="row.id" class="card adm-fb__item">
                <div class="adm-fb__item-head">
                    <div>
                        <div class="adm-fb__who">
                            {{ row.company ?? 'No company' }}
                            <span v-if="row.user" class="adm-fb__muted"> · {{ row.user }}</span>
                        </div>
                        <div class="adm-fb__muted">
                            <span dir="ltr">{{ row.email }}</span>
                            <span v-if="row.mobile"> · <span dir="ltr">{{ row.mobile }}</span></span>
                            · <span dir="ltr">{{ row.created_at }}</span>
                        </div>
                    </div>
                    <span class="badge" :class="badgeClass(row.status)">{{ statusLabel(row.status) }}</span>
                </div>

                <div class="adm-fb__message" dir="auto">{{ row.message }}</div>

                <div class="adm-fb__edit">
                    <template v-if="!showEditor(row)">
                        <div class="adm-fb__reply-head">
                            <span class="form-label">Your reply</span>
                            <span class="adm-fb__muted">Sent <span dir="ltr">{{ row.replied_at }}</span></span>
                            <span class="badge adm-fb__seen" :class="row.seen ? 'ok' : 'neutral'">{{ row.seen ? 'Read by the user' : 'Not read yet' }}</span>
                        </div>
                        <div class="adm-fb__reply" dir="auto">{{ row.reply }}</div>
                        <div class="adm-fb__actions">
                            <button :id="`fb-edit-${row.id}`" type="button" class="btn btn-ghost btn-sm adm-fb__edit-btn" @click="startEdit(row)">Edit reply</button>
                        </div>
                    </template>

                    <template v-else>
                        <label class="form-label" :for="`fb-reply-${row.id}`">Your reply</label>
                        <textarea :id="`fb-reply-${row.id}`" :value="draftFor(row)" dir="auto" rows="3" maxlength="2000" class="form-input" @input="drafts[row.id] = $event.target.value"></textarea>

                        <div class="adm-fb__actions">
                            <button type="button" class="btn btn-primary adm-fb__send" :disabled="!canSend(row)" @click="send(row)">Send reply</button>
                            <button v-if="row.reply" type="button" class="btn btn-ghost adm-fb__cancel" @click="cancelEdit(row)">Cancel</button>
                        </div>
                    </template>
                </div>
            </div>

            <div v-if="props.rows.links?.length > 3" class="adm-fb__pages">
                <template v-for="(link, i) in props.rows.links" :key="i">
                    <Link v-if="link.url" :href="link.url" class="btn btn-ghost btn-sm" :class="{ 'btn-primary': link.active }" preserve-scroll>{{ paginationLabel(link.label) }}</Link>
                </template>
            </div>
        </div>
    </AdminLayout>
</template>

<style scoped>
.adm-fb { display: flex; flex-direction: column; gap: 14px; }
.adm-fb__title { font-size: 22px; font-weight: 700; margin: 0; }
.adm-fb__sub { margin: 4px 0 0; color: var(--color-text-secondary); }
.adm-fb__stats { display: flex; gap: 10px; flex-wrap: wrap; }
.adm-fb__stat {
    display: flex; flex-direction: column; align-items: flex-start; gap: 2px;
    min-width: 8rem; padding: 10px 14px; cursor: pointer;
    border: 1px solid var(--color-border); border-radius: var(--radius-md);
    background: var(--color-surface); color: var(--color-text);
}
.adm-fb__stat--active { border-color: var(--color-primary); }
.adm-fb__stat-value { font-size: 22px; font-weight: 700; }
.adm-fb__stat-label { font-size: 12px; color: var(--color-text-secondary); }
.adm-fb__filters { padding: 12px 14px; }
.adm-fb__empty { padding: 20px; text-align: center; color: var(--color-text-secondary); }
.adm-fb__item { padding: 14px; display: flex; flex-direction: column; gap: 10px; }
.adm-fb__item-head { display: flex; justify-content: space-between; gap: 10px; align-items: flex-start; }
.adm-fb__who { font-weight: 700; }
.adm-fb__muted { color: var(--color-text-secondary); font-size: 13px; font-weight: 400; }
.adm-fb__message { white-space: pre-wrap; overflow-wrap: anywhere; padding: 10px 12px; border-radius: var(--radius-md); background: var(--color-surface-alt); }
.adm-fb__edit textarea { width: 100%; resize: vertical; margin-top: 4px; }
.adm-fb__actions { display: flex; gap: 10px; margin-top: 8px; align-items: center; }
.adm-fb__reply-head { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
.adm-fb__reply-head .form-label { margin: 0; }
.adm-fb__reply { margin-top: 6px; white-space: pre-wrap; overflow-wrap: anywhere; padding: 10px 12px; border-radius: var(--radius-md); border: 1px solid var(--color-border); }
.adm-fb__pages { display: flex; flex-wrap: wrap; gap: 6px; }
</style>
