// ══════════════════════════════════════════════════════════════════
//  staleDelete.js
//
//  Deleting something that is already gone (a stale page, or a double
//  click) makes the server answer 404. Inertia shows any non-Inertia
//  answer as a raw popup, which looks like a crash. The data is fine —
//  the record really is deleted — so say that in one line and refresh.
//
//  The server still answers 404 on purpose: it is the same answer for
//  "does not exist" and "belongs to another company".
// ══════════════════════════════════════════════════════════════════

export const ALREADY_DELETED = {
    en: 'This item was already deleted, so there is nothing more to do. The page has been refreshed.',
    ar: 'تم حذف هذا العنصر بالفعل، فلا يوجد ما يلزم فعله. تم تحديث الصفحة.',
};

/** True for a "not found" answer to a delete request. */
export function isStaleDelete(detail) {
    const status = detail?.response?.status;
    const method = String(detail?.response?.config?.method ?? detail?.method ?? '').toLowerCase();

    return status === 404 && method === 'delete';
}

export function alreadyDeletedMessage(locale) {
    return ALREADY_DELETED[locale] ?? ALREADY_DELETED.en;
}

/**
 * Hook for router.on('invalid'). Returns true when it handled the event.
 * `notify(message, type)` shows the toast; `refresh()` reloads the page.
 */
export function handleInvalid(event, { locale, notify, refresh }) {
    if (!isStaleDelete(event?.detail)) return false;

    event.preventDefault();
    notify(alreadyDeletedMessage(locale), 'danger');
    refresh();

    return true;
}
