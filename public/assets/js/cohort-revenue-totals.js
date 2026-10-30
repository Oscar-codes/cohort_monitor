/**
 * EDIT-004: preview of the revenue totals in the cohort forms.
 * Same rule as CohortService::revenueTotals(): with a B2B or B2C value the
 * total is B2B + B2C (an empty part counts as 0); with both empty the total
 * shown is data-legacy-total (the historical "sin desglose" total, or 0).
 * Display only; the server recalculates and stores the totals on save.
 */

'use strict';

(function () {
    function toCents(value) {
        const text = String(value || '').trim().replace(',', '.');
        if (!/^\d+(\.\d{1,2})?$/.test(text)) return null;
        const [units, decimals = ''] = text.split('.');
        return Number(units) * 100 + Number((decimals + '00').slice(0, 2));
    }

    function revenueTotal(parts, legacyTotal) {
        const filled = parts.filter(value => String(value || '').trim() !== '');
        if (filled.length === 0) return legacyTotal;

        let cents = 0;
        for (const value of filled) {
            const partCents = toCents(value);
            if (partCents === null) return '—';
            cents += partCents;
        }
        return (cents / 100).toFixed(2);
    }

    function init() {
        document.querySelectorAll('[data-revenue-total]').forEach(output => {
            const metric = output.getAttribute('data-revenue-total');
            const parts = Array.from(document.querySelectorAll(`[data-revenue-part="${metric}"]`));
            const legacyTotal = output.getAttribute('data-legacy-total') || '0.00';

            function sync() {
                output.value = revenueTotal(parts.map(part => part.value), legacyTotal);
            }

            parts.forEach(part => {
                part.addEventListener('input', sync);
                part.addEventListener('change', sync);
            });
            sync();
        });
    }

    document.addEventListener('DOMContentLoaded', init);
})();
