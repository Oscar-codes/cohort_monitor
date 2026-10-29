/**
 * EDIT-003: preview of the admission deadline in the cohort forms.
 * Same rule as CohortStatus::admissionDeadline(): 3 business days (Monday to
 * Friday) before the start date, holidays not considered. Display only; the
 * server recalculates and stores it on save.
 */

'use strict';

(function () {
    const BUSINESS_DAYS = 3;
    const EMPTY_LABEL = 'Sin fecha de inicio';

    function admissionDeadline(startDate) {
        const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(startDate || ''));
        if (!match) return null;

        const date = new Date(Date.UTC(Number(match[1]), Number(match[2]) - 1, Number(match[3])));
        if (date.getUTCMonth() !== Number(match[2]) - 1) return null;

        let counted = 0;
        while (counted < BUSINESS_DAYS) {
            date.setUTCDate(date.getUTCDate() - 1);
            const weekday = date.getUTCDay(); // 0 = Sunday, 6 = Saturday
            if (weekday !== 0 && weekday !== 6) {
                counted++;
            }
        }

        const pad = value => String(value).padStart(2, '0');
        return `${pad(date.getUTCDate())}/${pad(date.getUTCMonth() + 1)}/${date.getUTCFullYear()}`;
    }

    function init() {
        const start = document.getElementById('start_date');
        const output = document.querySelector('[data-admission-deadline]');
        if (!start || !output) return;

        function sync() {
            output.value = admissionDeadline(start.value) || EMPTY_LABEL;
        }

        start.addEventListener('input', sync);
        start.addEventListener('change', sync);
        sync();
    }

    document.addEventListener('DOMContentLoaded', init);
})();
