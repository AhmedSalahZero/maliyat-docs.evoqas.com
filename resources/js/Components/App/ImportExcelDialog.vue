<script setup>
// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — ImportExcelDialog.vue
//  Location: resources/js/Components/App/ImportExcelDialog.vue
//
//  <ImportExcelDialog v-model:open="importOpen" entity="customers" />
//
//  Excel import for one settings list (App\Http\Controllers\App\
//  ImportController): upload the filled template (its download
//  button sits on the page next to "Import from Excel"), then follow
//  the queued job (ProcessImportJob) until it ends.
//
//  The file is saved only if every row passes. When it does not,
//  the dialog lists each problem with its row, column and reason.
//
//  The run is followed even after the dialog is closed, and picked
//  up again after a reload (the "latest" endpoint), so leaving the
//  screen never loses the result or the errors.
// ══════════════════════════════════════════════════════════════════

import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import axios from 'axios';
import FormInstructions from '@/Components/App/FormInstructions.vue';
import { useAppTranslations } from '@/composables/useAppTranslations';

const props = defineProps({
    open:     { type: Boolean, default: false },
    entity:   { type: String, required: true },
});

const emit = defineEmits(['update:open']);

const { t, locale } = useAppTranslations();

const POLL_EVERY_MS = 1500;
const POLL_FOR_MS   = 20 * 60 * 1000;

const file        = ref(null);
const fileInput   = ref(null);
const uploading   = ref(false);
const uploadError = ref('');
const dragOver    = ref(false);
const run        = ref(null);   // ImportRun::toStatusArray()
const pollStopped = ref(false);  // gave up waiting; the run may still finish

let pollTimer = null;
let pollStartedAt = 0;

// Set on unmount (switching tabs remounts the page). A request that
// was already on its way must not start the polling again after it.
let unmounted = false;

const ACTIVE = ['pending', 'validating', 'saving'];

const isActive = computed(() => run.value && ACTIVE.includes(run.value.status));

const percent = computed(() => {
    if (!run.value || run.value.status !== 'validating' || !run.value.total_rows) return null;
    return Math.min(100, Math.round((run.value.processed_rows / run.value.total_rows) * 100));
});

const hiddenErrors = computed(() => {
    if (!run.value) return 0;
    return Math.max(0, run.value.error_count - (run.value.errors?.length ?? 0));
});

const title = computed(() => t(`import_title_${props.entity}`));

// Arabic needs a form for 1, for 2, and for 3 to 10.
function countText(key, count) {
    let form = '';
    if (count === 1) form = '_one';
    else if (count === 2) form = '_two';
    else if (count >= 3 && count <= 10) form = '_few';
    return t(`${key}${form}`, { count });
}

// A signed-out user (trial ended, account turned off) gets the login
// page back instead of JSON. Reload so the app shows why.
function isRunData(data) {
    return data && typeof data === 'object' && Number.isInteger(data.id) && typeof data.status === 'string';
}

function signedOut() {
    stopPolling();
    window.location.reload();
}

const showStrip = computed(() => !props.open && run.value
    && (isActive.value || ['failed_validation', 'failed'].includes(run.value.status)));

// A cell can hold a very long text (the "too long" error is exactly
// that case); show the start of it, the full text is in the tooltip.
function shortValue(value) {
    if (value === null || value === undefined || value === '') return '—';
    const text = String(value);
    return text.length > 40 ? `${text.slice(0, 40)}…` : text;
}

function close() {
    emit('update:open', false);
}

function reset() {
    stopPolling();
    run.value = null;
    file.value = null;
    uploadError.value = '';
    pollStopped.value = false;
    if (fileInput.value) fileInput.value.value = '';
}

function onFileChange(event) {
    file.value = event.target.files?.[0] ?? null;
    uploadError.value = '';
}

// A dropped file skips the input's accept filter; a wrong type is
// refused by the server (422) and its message shows here.
function onDrop(event) {
    dragOver.value = false;
    const dropped = event.dataTransfer?.files?.[0];
    if (!dropped) return;
    file.value = dropped;
    uploadError.value = '';
    if (fileInput.value) fileInput.value.value = '';
}

function fileSize(bytes) {
    if (bytes < 1024) return `${bytes} B`;
    if (bytes < 1024 * 1024) return `${Math.round(bytes / 1024)} KB`;
    return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
}

async function upload() {
    if (!file.value || uploading.value) return;

    uploading.value = true;
    uploadError.value = '';

    const body = new FormData();
    body.append('file', file.value);

    try {
        const { data } = await axios.post(route('app.imports.store', props.entity), body);
        if (unmounted) return;
        if (!Number.isInteger(data?.id)) {
            signedOut();
            return;
        }
        follow(data.id);
    } catch (error) {
        const response = error?.response;

        // 409: someone else's file for this list is still running. Its
        // result is not this user's, so it is not followed here; the
        // chosen file stays selected to upload again once it ends.
        if ((response?.status === 409 || response?.status === 503) && response.data?.message) {
            uploadError.value = response.data.message;
        } else if (response?.status === 429) {
            // Too many uploads in a minute. The chosen file stays
            // selected so the person can simply try again shortly.
            uploadError.value = t('import_too_many');
        } else if (response?.status === 422) {
            uploadError.value = response.data?.errors?.file?.[0] ?? t('import_upload_error');
        } else {
            uploadError.value = t('import_upload_error');
        }
    } finally {
        uploading.value = false;
    }
}

function follow(id) {
    run.value = { id, status: 'pending', total_rows: 0, processed_rows: 0, error_count: 0, errors: [] };
    pollStopped.value = false;
    startPolling();
}

function startPolling() {
    stopPolling();
    pollStartedAt = Date.now();
    poll();
}

function stopPolling() {
    clearTimeout(pollTimer);
    pollTimer = null;
}

async function poll() {
    if (!run.value) return;

    try {
        const { data } = await axios.get(route('app.imports.show', run.value.id));
        if (unmounted) return;
        if (!isRunData(data)) {
            signedOut();
            return;
        }
        const wasActive = isActive.value;
        run.value = data;

        if (wasActive && data.status === 'completed') {
            onCompleted();
        }
    } catch {
        // A network blip: try again on the next tick.
    }

    if (unmounted || !isActive.value) return;

    if (Date.now() - pollStartedAt > POLL_FOR_MS) {
        pollStopped.value = true;
        return;
    }

    pollTimer = setTimeout(poll, POLL_EVERY_MS);
}

function onCompleted() {
    const message = countText('import_done', run.value.total_rows);

    if (!props.open) {
        window.dispatchEvent(new CustomEvent('maliyat:toast', { detail: { message, type: 'success' } }));
        run.value = null;
    }

    router.reload({ preserveScroll: true });
}

function checkAgain() {
    pollStopped.value = false;
    startPolling();
}

function startOver() {
    reset();
}

function reopen() {
    emit('update:open', true);
}

// After a reload, or on switching tabs: pick up a run that is still
// working, or one that failed recently, so its errors are not lost.
async function loadLatest() {
    reset();

    try {
        const response = await axios.get(route('app.imports.latest', props.entity));
        if (unmounted) return;
        if (response.status === 200 && isRunData(response.data)) {
            run.value = response.data;
            if (isActive.value) startPolling();
        }
    } catch {
        // Nothing to resume.
    }
}

watch(() => props.entity, loadLatest, { immediate: true });

// Opening the dialog after a finished upload starts a new one.
watch(() => props.open, (open) => {
    if (open && run.value?.status === 'completed') reset();
});

onBeforeUnmount(() => {
    unmounted = true;
    stopPolling();
});
</script>

<template>
    <!-- Shown on the page while the dialog is closed -->
    <div v-if="showStrip" class="import-strip" :class="{ 'import-strip--bad': !isActive }">
        <span v-if="isActive">{{ t('import_running_strip') }}</span>
        <span v-else>{{ t('import_failed_strip') }}</span>
        <button type="button" class="btn btn-ghost btn-sm" @click="reopen">{{ t('import_view') }}</button>
    </div>

    <transition name="fade-in">
        <div v-if="props.open" class="modal-backdrop" @click.self="close">
            <div class="modal-sheet slide-up import-sheet" role="dialog" aria-modal="true" :aria-label="title">
                <div class="modal-sheet__handle"></div>
                <h2 class="import-title">{{ title }}</h2>

                <!-- Before upload: how-to and file -->
                <template v-if="!run">
                    <FormInstructions
                        form-key="import"
                        :steps="['howto_import_1', 'howto_import_2', 'howto_import_3', 'howto_import_4']"
                    />

                    <!-- The template, right beside the file chooser: download it,
                         fill it in, then choose or drop the file below. -->
                    <a
                        :href="route('app.imports.template', { entity: props.entity, lang: locale })"
                        class="btn btn-ghost btn-block import-template-btn"
                        download
                    >
                        {{ t('import_download_template') }}
                    </a>

                    <label
                        class="import-drop"
                        :class="{ 'import-drop--over': dragOver, 'import-drop--chosen': file }"
                        @dragover.prevent="dragOver = true"
                        @dragleave="dragOver = false"
                        @drop.prevent="onDrop"
                    >
                        <input
                            ref="fileInput"
                            class="import-drop__input"
                            type="file"
                            accept=".xlsx,.xls"
                            :aria-label="t('import_file_label')"
                            @change="onFileChange"
                        >
                        <span class="import-drop__icon" aria-hidden="true">
                            <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z" />
                                <polyline points="14 3 14 8 19 8" />
                                <line x1="9" y1="13" x2="15" y2="17" />
                                <line x1="15" y1="13" x2="9" y2="17" />
                            </svg>
                        </span>
                        <template v-if="file">
                            <span class="import-drop__name" dir="auto">{{ file.name }}</span>
                            <span class="import-drop__hint">{{ fileSize(file.size) }} · <span class="import-drop__link">{{ t('import_change_file') }}</span></span>
                        </template>
                        <template v-else>
                            <span class="import-drop__title">{{ t('import_choose_file') }}</span>
                            <span class="import-drop__hint">{{ t('import_drop_hint') }}</span>
                        </template>
                    </label>

                    <!-- Outside the how-to panel, which can stay collapsed. -->
                    <p class="form-hint">{{ t('import_rule_hint') }}</p>

                    <div v-if="uploadError" class="form-error" role="alert">{{ uploadError }}</div>

                    <div class="import-actions">
                        <button type="button" class="btn btn-ghost" @click="close">{{ t('cancelBtn') }}</button>
                        <button type="button" class="btn btn-primary btn-block" :disabled="!file || uploading" @click="upload">
                            {{ uploading ? t('import_uploading') : t('import_upload_btn') }}
                        </button>
                    </div>
                </template>

                <!-- Working -->
                <template v-else-if="isActive">
                    <div v-if="uploadError" class="form-error" role="alert">{{ uploadError }}</div>
                    <p class="import-status" role="status" aria-live="polite">
                        <template v-if="run.status === 'pending'">{{ t('import_waiting') }}</template>
                        <template v-else-if="run.status === 'validating'">
                            {{ t('import_checking', { done: run.processed_rows, total: run.total_rows }) }}
                        </template>
                        <template v-else>{{ t('import_saving') }}</template>
                    </p>

                    <div
                        class="import-bar"
                        role="progressbar"
                        :aria-label="t('import_progress_label')"
                        :aria-valuenow="percent ?? undefined"
                        aria-valuemin="0"
                        aria-valuemax="100"
                    >
                        <div v-if="percent !== null" class="import-bar__fill" :style="{ width: `${percent}%` }"></div>
                        <div v-else class="import-bar__fill import-bar__fill--moving"></div>
                    </div>
                    <p v-if="percent !== null" class="import-percent">{{ percent }}%</p>

                    <p class="form-hint">{{ t('import_can_close') }}</p>

                    <p v-if="pollStopped" class="form-error">{{ t('import_poll_timeout') }}</p>

                    <div class="import-actions">
                        <button v-if="pollStopped" type="button" class="btn btn-ghost" @click="checkAgain">{{ t('import_check_again') }}</button>
                        <button type="button" class="btn btn-ghost btn-block" @click="close">{{ t('import_close') }}</button>
                    </div>
                </template>

                <!-- Saved -->
                <template v-else-if="run.status === 'completed'">
                    <p class="import-status import-status--ok" role="status">{{ countText('import_done', run.total_rows) }}</p>
                    <div class="import-actions">
                        <button type="button" class="btn btn-primary btn-block" @click="close">{{ t('import_close') }}</button>
                    </div>
                </template>

                <!-- Not saved: rows with problems -->
                <template v-else-if="run.status === 'failed_validation'">
                    <p class="import-status import-status--bad" role="alert">{{ countText('import_failed_validation_title', run.error_count) }}</p>
                    <p class="form-hint">{{ t('import_failed_validation_hint') }}</p>

                    <div class="report-table-wrap import-errors">
                        <table class="report-table">
                            <thead>
                                <tr>
                                    <th class="num">{{ t('import_col_row') }}</th>
                                    <th>{{ t('import_col_column') }}</th>
                                    <th>{{ t('import_col_value') }}</th>
                                    <th>{{ t('import_col_reason') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="(error, i) in run.errors" :key="i">
                                    <td class="num">{{ error.row }}</td>
                                    <td dir="auto">{{ error.column || '—' }}</td>
                                    <td class="import-errors__value" dir="auto" :title="error.value ?? ''">{{ shortValue(error.value) }}</td>
                                    <td dir="auto">{{ error.message }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <p v-if="hiddenErrors > 0" class="form-hint">{{ countText('import_more_errors', hiddenErrors) }}</p>

                    <div class="import-actions">
                        <button type="button" class="btn btn-ghost" @click="close">{{ t('import_close') }}</button>
                        <button type="button" class="btn btn-primary btn-block" @click="startOver">{{ t('import_try_again') }}</button>
                    </div>
                </template>

                <!-- Not saved: something went wrong on our side -->
                <template v-else>
                    <p class="import-status import-status--bad" role="alert">{{ t('import_failed') }}</p>
                    <div class="import-actions">
                        <button type="button" class="btn btn-ghost" @click="close">{{ t('import_close') }}</button>
                        <button type="button" class="btn btn-primary btn-block" @click="startOver">{{ t('import_try_again') }}</button>
                    </div>
                </template>
            </div>
        </div>
    </transition>
</template>

<style scoped>
.import-sheet { max-width: 640px; margin: 0 auto; max-height: 88vh; overflow-y: auto; }
.import-template-btn { margin-bottom: 10px; text-align: center; }
.import-title { font-family: var(--font-heading); font-size: 17px; font-weight: 700; margin-bottom: 14px; }

.import-drop {
    position: relative;
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 4px;
    padding: 22px 16px;
    border: 2px dashed var(--color-border);
    border-radius: var(--radius-md);
    background: var(--color-surface-alt);
    text-align: center;
    cursor: pointer;
    transition: border-color var(--duration-fast) var(--ease-out), background var(--duration-fast) var(--ease-out);
}

.import-drop:hover,
.import-drop--over { border-color: var(--color-primary); background: var(--color-primary-soft); }

.import-drop--chosen { border-style: solid; border-color: var(--color-primary); }

/* Hidden but still focusable, so the keyboard reaches it; the ring
   is drawn on the whole box instead. */
.import-drop__input {
    position: absolute;
    width: 1px;
    height: 1px;
    opacity: 0;
    overflow: hidden;
}

.import-drop:focus-within { outline: 2px solid var(--color-primary); outline-offset: 2px; }

.import-drop__icon { color: var(--color-primary); margin-bottom: 4px; }
.import-drop__title { font-size: 14.5px; font-weight: 600; color: var(--color-primary-dark); }
.import-drop__name { font-size: 14.5px; font-weight: 600; max-width: 100%; overflow-wrap: anywhere; }
.import-drop__hint { font-size: 12.5px; color: var(--color-text-muted); }
.import-drop__link { color: var(--color-primary); text-decoration: underline; }

.import-actions { display: flex; gap: 10px; margin-top: 16px; }

.import-status { font-size: 14.5px; font-weight: 600; margin: 4px 0 10px; }
.import-status--ok { color: var(--color-success, #1a7f37); }
.import-status--bad { color: var(--color-danger); }

.import-bar {
    position: relative;
    height: 10px;
    border-radius: var(--radius-pill);
    background: var(--color-surface-alt);
    overflow: hidden;
}

.import-bar__fill {
    height: 100%;
    background: var(--color-primary);
    border-radius: inherit;
    transition: width 0.4s ease;
}

.import-bar__fill--moving {
    width: 35%;
    animation: import-slide 1.2s ease-in-out infinite;
}

@keyframes import-slide {
    from { transform: translateX(-100%); }
    to   { transform: translateX(290%); }
}

/* In Arabic the bar starts at the right, so it moves the other way. */
[dir="rtl"] .import-bar__fill--moving { animation-name: import-slide-rtl; }

@keyframes import-slide-rtl {
    from { transform: translateX(100%); }
    to   { transform: translateX(-290%); }
}

.import-percent { font-size: 13px; color: var(--color-text-muted); margin: 6px 0 0; text-align: end; }

.import-errors { max-height: 45vh; overflow: auto; margin-top: 8px; }
.import-errors__value { max-width: 180px; overflow-wrap: anywhere; color: var(--color-text-muted); }

.import-strip {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    padding: 10px 14px;
    margin-bottom: 12px;
    border-radius: var(--radius-md);
    background: var(--color-surface-alt);
    font-size: 13.5px;
}

.import-strip--bad { color: var(--color-danger); }
</style>
