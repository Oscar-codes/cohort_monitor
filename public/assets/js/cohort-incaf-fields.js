/**
 * EDIT-001: INCAF fields (create / edit) only for INCAF projects.
 * Same rule as CohortService::isIncafProject(): the project starts with
 * "INCAF", ignoring case and leading spaces. Hidden fields are disabled so
 * they are not sent; fields locked by role (readonly) stay locked.
 */

'use strict';

(function () {
    const INCAF_PROJECT = /^\s*incaf/i;

    function init() {
        const project = document.getElementById('related_project');
        const group = document.querySelector('[data-incaf-fields]');
        if (!project || !group) return;

        const inputs = Array.from(group.querySelectorAll('input'));

        function sync() {
            const isIncaf = INCAF_PROJECT.test(project.value);
            group.hidden = !isIncaf;
            inputs.forEach(function (input) {
                if (!input.hasAttribute('readonly')) {
                    input.disabled = !isIncaf;
                }
            });
        }

        project.addEventListener('input', sync);
        project.addEventListener('change', sync);
        sync();
    }

    document.addEventListener('DOMContentLoaded', init);
})();
