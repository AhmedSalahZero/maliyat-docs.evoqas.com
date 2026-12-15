<script setup>
// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — OpeningBalancePrompt.vue
//
//  Invites a company admin to enter the opening balances while the
//  six months after the company was created last. The server decides
//  who sees it (page.props.openingBalancePrompt.show); this shows it
//  once per browser visit and, when "do not show again" is ticked,
//  saves that on the server so it stays away on every device.
// ══════════════════════════════════════════════════════════════════
import { ref, computed } from 'vue';
import { usePage, router } from '@inertiajs/vue3';
import { useAppTranslations } from '@/composables/useAppTranslations';

const page = usePage();
// Per user: "Later" by one admin must not hide it from another who signs
// in on the same tab.
const SEEN_KEY = `maliyat:ob-prompt-seen:${page.props.auth?.user?.id ?? ''}`;
const { t, locale } = useAppTranslations();

const prompt = computed(() => page.props.openingBalancePrompt ?? { show: false, last_day: null });
const dontShow = ref(false);
const closed = ref(sessionStorage.getItem(SEEN_KEY) === '1');

const visible = computed(() => prompt.value.show && !closed.value && !route().current('app.opening-balance.*'));

const lastDay = computed(() => {
    const value = prompt.value.last_day;
    if (!value) return '';
    const date = new Date(`${value}T00:00:00`);
    if (Number.isNaN(date.getTime())) return value;
    return new Intl.DateTimeFormat(locale.value === 'ar' ? 'ar-EG' : 'en-GB', {
        day: '2-digit', month: 'short', year: 'numeric',
    }).format(date);
});

// `then` runs after the choice is saved. Two Inertia visits at once
// would cancel the first, so going to the page waits for the save.
function close(then = null) {
    closed.value = true;
    sessionStorage.setItem(SEEN_KEY, '1');
    if (!dontShow.value) {
        then?.();
        return;
    }
    router.patch(route('app.preferences.opening-balance-prompt'), {}, {
        preserveState: true,
        preserveScroll: true,
        onFinish: () => then?.(),
    });
}

function goToPage() {
    close(() => router.visit(route('app.opening-balance.index')));
}
</script>

<template>
    <transition name="fade-in">
        <div v-if="visible" class="modal-backdrop" @click.self="close()">
            <div class="modal-sheet ob-prompt slide-up" role="dialog" aria-modal="true" aria-labelledby="ob-prompt-title">
                <div class="modal-sheet__handle"></div>
                <h2 id="ob-prompt-title" class="ob-prompt__title">{{ t('ob_prompt_title') }}</h2>
                <p class="ob-prompt__body">{{ t('ob_prompt_body', { date: lastDay }) }}</p>
                <label class="ob-prompt__check">
                    <input v-model="dontShow" type="checkbox" />
                    <span>{{ t('ob_prompt_dont_show') }}</span>
                </label>
                <div class="ob-prompt__actions">
                    <button type="button" class="btn btn-ghost" @click="close()">{{ t('ob_prompt_later') }}</button>
                    <button type="button" class="btn btn-primary" @click="goToPage">{{ t('ob_prompt_go') }}</button>
                </div>
            </div>
        </div>
    </transition>
</template>

<style scoped>
.ob-prompt { max-width: 440px; margin: 0 auto; }
.ob-prompt__title { font-family: var(--font-heading); font-size: 16.5px; font-weight: 700; color: var(--color-text-primary); margin-bottom: 8px; }
.ob-prompt__body { font-size: 13.5px; color: var(--color-text-secondary); line-height: 1.6; margin-bottom: 14px; }
.ob-prompt__check { display: flex; align-items: center; gap: 8px; font-size: 13px; color: var(--color-text-secondary); margin-bottom: 18px; cursor: pointer; }
.ob-prompt__check input { width: 16px; height: 16px; accent-color: var(--color-primary); }
.ob-prompt__actions { display: flex; gap: 10px; }
.ob-prompt__actions .btn { flex: 1; text-align: center; }
</style>
