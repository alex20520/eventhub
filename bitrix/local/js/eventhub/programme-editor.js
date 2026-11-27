(function () {
    'use strict';

    function initialize() {
        document.querySelectorAll('[data-programme-editor]').forEach(function (editor) {
            if (editor.dataset.ready) return;
            editor.dataset.ready = '1';
            var rows = editor.querySelector('[data-programme-rows]');
            var mode = editor.querySelector('[data-programme-state]');
            var add = editor.querySelector('[data-programme-add]');
            var sequence = 0;
            rows.querySelectorAll('[data-programme-row]').forEach(function (row) {
                var match = row.querySelector('input[name]').name.match(/\[items\]\[(\d+)\]/);
                if (match) sequence = Math.max(sequence, Number(match[1]) + 1);
            });

            function refresh() {
                var enabled = mode.value === 'items';
                editor.querySelector('[data-programme-count]').value = String(rows.children.length);
                rows.hidden = !enabled;
                add.disabled = !enabled || rows.children.length >= 100;
                Array.from(rows.children).forEach(function (row, index) {
                    row.querySelectorAll('input, textarea, select, button').forEach(function (field) {
                        field.disabled = !enabled;
                    });
                    row.querySelector('[data-programme-up]').disabled = !enabled || index === 0;
                    row.querySelector('[data-programme-down]').disabled = !enabled || index === rows.children.length - 1;
                });
            }

            mode.addEventListener('change', refresh);
            editor.addEventListener('click', function (event) {
                var button = event.target.closest('button');
                if (!button || !editor.contains(button)) return;
                var row = button.closest('[data-programme-row]');
                if (button.hasAttribute('data-programme-add') && rows.children.length < 100) {
                    var fragment = editor.querySelector('template').content.cloneNode(true);
                    fragment.querySelectorAll('[name]').forEach(function (field) {
                        field.name = field.name.replace('__ROW__', String(sequence));
                    });
                    sequence += 1;
                    rows.appendChild(fragment);
                } else if (row && button.hasAttribute('data-programme-remove')) {
                    row.remove();
                } else if (row && button.hasAttribute('data-programme-up') && row.previousElementSibling) {
                    rows.insertBefore(row, row.previousElementSibling);
                } else if (row && button.hasAttribute('data-programme-down') && row.nextElementSibling) {
                    rows.insertBefore(row.nextElementSibling, row);
                }
                refresh();
            });
            refresh();
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initialize);
    } else {
        initialize();
    }
    if (window.BX && window.BX.addCustomEvent) {
        window.BX.addCustomEvent('onAjaxSuccess', initialize);
    }
})();
