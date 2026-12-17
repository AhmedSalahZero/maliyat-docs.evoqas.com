<script setup>
// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — FeedbackModal.vue
//  Location: resources/js/Components/App/FeedbackModal.vue
//
//  <FeedbackModal v-model:open="feedbackOpen" :email="..." v-model:unread="n" />
//
//  Questions & Recommendations / أسئلة و توصيات — opened from the
//  button in the top bar.
//
//  Two tabs:
//    • New message — the user's email (read-only), a mobile number
//      (optional) and a text box. Sent to the super admin.
//    • My messages — what this user sent before, with the super
//      admin's reply and status. Opening it marks the replies as
//      read, which clears the dot on the top-bar button. The pop-up
//      opens on this tab whenever the user has sent anything, so
//      earlier messages and replies are in view straight away.
//
//  Talks to App\Http\Controllers\App\FeedbackController (plain JSON).
// ══════════════════════════════════════════════════════════════════

import { ref, watch } from 'vue';
import axios from 'axios';
import { useAppTranslations } from '@/composables/useAppTranslations';

const props = defineProps({
    open:   { type: Boolean, default: false },
    email:  { type: String, default: '' },
    unread: { type: Number, default: 0 },
});

const emit = defineEmits(['update:open', 'update:unread']);

const { t } = useAppTranslations();

const tab      = ref('new');         // 'new' | 'mine'
const mobile   = ref('');
const message  = ref('');
const sending  = ref(false);
const sent     = ref(false);
const errors   = ref({});
const loading  = ref(false);
const messages = ref([]);
const tabPicked = ref(false);       // the user chose a tab (or started typing) since opening

const JSON_HEADERS = { headers: { Accept: 'application/json' } };

async function load() {
    loading.value = true;
    try {
        const { data } = await axios.get(route('app.feedback.index'), JSON_HEADERS);
        messages.value = data.messages ?? [];
        emit('update:unread', data.unread ?? 0);
        if (!mobile.value && data.last_mobile) mobile.value = data.last_mobile;
    } catch {
        // The list is a convenience; a failure must not block sending.
    } finally {
        loading.value = false;
    }
}

async function markSeen() {
    if (props.unread === 0) return;
    try {
        await axios.post(route('app.feedback.seen'), {}, JSON_HEADERS);
        emit('update:unread', 0);
        window.__feedbackChecked = { ...(window.__feedbackChecked ?? {}), at: Date.now(), unread: 0 };
        messages.value = messages.value.map((m) => ({ ...m, unread: false }));
    } catch {
        // Stays unread; it will be tried again next time.
    }
}

function show(which) {
    tabPicked.value = true;
    tab.value = which;
    sent.value = false;
    if (which === 'mine') markSeen();
}

watch(() => props.open, (isOpen) => {
    if (!isOpen) return;
    sent.value = false;
    errors.value = {};
    tabPicked.value = false;
    // Somebody with an unread reply is here to read it.
    tab.value = props.unread > 0 ? 'mine' : 'new';
    load().then(() => {
        // Closed before the list came back: nothing was seen.
        if (!props.open) return;
        // Whoever has sent anything sees their messages first.
        if (!tabPicked.value && messages.value.length > 0) tab.value = 'mine';
        if (tab.value === 'mine') markSeen();
    });
});

function close() {
    emit('update:open', false);
}

async function send() {
    if (sending.value) return;
    sending.value = true;
    errors.value = {};
    sent.value = false;

    try {
        await axios.post(route('app.feedback.store'), {
            mobile: mobile.value || null,
            message: message.value,
        }, JSON_HEADERS);
        message.value = '';
        sent.value = true;
        await load();
    } catch (error) {
        if (error?.response?.status === 422) {
            errors.value = Object.fromEntries(
                Object.entries(error.response.data?.errors ?? {}).map(([k, v]) => [k, v[0]]),
            );
        } else if (error?.response?.status === 429) {
            errors.value = { message: t('feedback_too_many') };
        } else {
            errors.value = { message: t('feedback_failed') };
        }
    } finally {
        sending.value = false;
    }
}

function statusKey(status) {
    return { new: 'feedback_status_new', done: 'feedback_status_done' }[status] ?? 'feedback_status_new';
}

function statusClass(status) {
    return { new: 'neutral', done: 'ok' }[status] ?? 'neutral';
}
</script>

<template>
    <transition name="fade-in">
        <div v-if="props.open" class="modal-backdrop" @click.self="close">
            <div class="modal-sheet fb-sheet slide-up" role="dialog" aria-modal="true" :aria-label="t('feedback_title')">
                <div class="modal-sheet__handle"></div>

                <h2 class="fb-title">{{ t('feedback_title') }}</h2>

                <div class="fb-tabs" role="tablist">
                    <button type="button" role="tab" class="fb-tab" :class="{ 'fb-tab--active': tab === 'new' }" @click="show('new')">
                        {{ t('feedback_tab_new') }}
                    </button>
                    <button type="button" role="tab" class="fb-tab" :class="{ 'fb-tab--active': tab === 'mine' }" @click="show('mine')">
                        {{ t('feedback_tab_mine') }}
                        <span v-if="props.unread > 0" class="fb-count">{{ props.unread }}</span>
                    </button>
                </div>

                <!-- ── New message ─────────────────────────────── -->
                <form v-if="tab === 'new'" class="fb-form" @submit.prevent="send">
                    <div class="field">
                        <label for="fb-email">{{ t('feedback_email_lbl') }}</label>
                        <input id="fb-email" type="email" :value="props.email" readonly class="fb-readonly" dir="ltr">
                    </div>

                    <div class="field">
                        <label for="fb-mobile">{{ t('feedback_mobile_lbl') }}</label>
                        <input id="fb-mobile" v-model="mobile" type="tel" maxlength="30" autocomplete="tel" dir="ltr">
                        <div v-if="errors.mobile" class="form-error">{{ errors.mobile }}</div>
                    </div>

                    <div class="field">
                        <label for="fb-message">{{ t('feedback_message_lbl') }}</label>
                        <textarea id="fb-message" v-model="message" @focus="tabPicked = true" rows="5" maxlength="2000" :placeholder="t('feedback_message_hint')"></textarea>
                        <div v-if="errors.message" class="form-error">{{ errors.message }}</div>
                    </div>

                    <div v-if="sent" class="alert info" role="status">{{ t('feedback_sent') }}</div>

                    <div class="fb-actions">
                        <button type="button" class="btn btn-ghost" @click="close">{{ t('feedback_close') }}</button>
                        <button type="submit" class="btn btn-primary" :disabled="sending || message.trim().length < 5">{{ t('feedback_send') }}</button>
                    </div>
                </form>

                <!-- ── My messages ─────────────────────────────── -->
                <div v-else class="fb-list">
                    <div v-if="loading && messages.length === 0" class="meta">…</div>
                    <div v-else-if="messages.length === 0" class="empty">{{ t('feedback_none_yet') }}</div>

                    <div v-for="m in messages" :key="m.id" class="fb-item" :class="{ 'fb-item--unread': m.unread }">
                        <div class="fb-item__head">
                            <span class="badge" :class="statusClass(m.status)">{{ t(statusKey(m.status)) }}</span>
                            <span class="meta" dir="ltr">{{ m.created_at }}</span>
                        </div>
                        <div class="fb-item__text">{{ m.message }}</div>

                        <div v-if="m.reply" class="fb-reply">
                            <div class="fb-reply__label">{{ t('feedback_reply_lbl') }}</div>
                            <div class="fb-item__text">{{ m.reply }}</div>
                        </div>
                        <div v-else class="meta">{{ t('feedback_waiting') }}</div>
                    </div>

                    <div class="fb-actions">
                        <button type="button" class="btn btn-ghost" @click="close">{{ t('feedback_close') }}</button>
                    </div>
                </div>
            </div>
        </div>
    </transition>
</template>

<style scoped>
.fb-sheet { max-width: 520px; margin: 0 auto; }
.fb-title { font-family: var(--font-heading); font-size: 17px; font-weight: 700; margin-bottom: 12px; color: var(--color-text-primary); }

.fb-tabs { display: flex; gap: 6px; margin-bottom: 14px; }
.fb-tab {
    flex: 1;
    padding: 9px 12px;
    border-radius: var(--radius-md);
    border: 1px solid var(--color-border);
    background: var(--color-surface);
    color: var(--color-text);
    font-weight: 600;
    cursor: pointer;
}
.fb-tab--active { background: var(--color-primary); border-color: var(--color-primary); color: var(--color-on-primary, #fff); }
.fb-count {
    display: inline-block;
    min-width: 18px;
    margin-inline-start: 6px;
    padding: 0 5px;
    border-radius: 999px;
    background: var(--color-danger, #d33);
    color: #fff;
    font-size: 11px;
    line-height: 18px;
}

.fb-form .field { margin-bottom: 12px; }
.fb-form textarea { width: 100%; resize: vertical; }
.fb-readonly { background: var(--color-surface-alt); color: var(--color-text-secondary); cursor: not-allowed; }

.fb-actions { display: flex; gap: 10px; justify-content: flex-end; margin-top: 14px; }

.fb-list { display: flex; flex-direction: column; gap: 10px; }
.fb-item { border: 1px solid var(--color-border); border-radius: var(--radius-md); padding: 10px 12px; }
.fb-item--unread { border-color: var(--color-primary); }
.fb-item__head { display: flex; justify-content: space-between; align-items: center; gap: 8px; margin-bottom: 6px; }
.fb-item__text { white-space: pre-wrap; overflow-wrap: anywhere; }
.fb-reply { margin-top: 8px; padding: 8px 10px; border-radius: var(--radius-md); background: var(--color-surface-alt); }
.fb-reply__label { font-size: 12px; font-weight: 700; margin-bottom: 4px; color: var(--color-primary); }
</style>
