(function () {
    'use strict';

    function offsetAt(formatter, timestamp) {
        var zone = formatter.formatToParts(timestamp).find(function (part) {
            return part.type === 'timeZoneName';
        }).value;
        return zone === 'GMT' ? '+00:00' : zone.slice(3);
    }

    function wallTime(timestamp, offset) {
        var minutes = Number(offset.slice(1, 3)) * 60 + Number(offset.slice(4, 6));
        return new Date(timestamp + (offset[0] === '-' ? -1 : 1) * minutes * 60000)
            .toISOString().slice(0, 19);
    }

    function formatterFor(zone) {
        return new Intl.DateTimeFormat('en', { timeZone: zone, timeZoneName: 'longOffset' });
    }

    function initialize(root) {
        root.querySelectorAll('[data-eventhub-time]').forEach(function (container) {
            var raw = container.querySelector(':scope > input[type=text]');
            var zone = container.closest('form')?.querySelector('[data-eventhub-zone]');
            if (!raw || !zone) return;

            var saved = raw.value;
            var savedZone = zone.value;
            var timestamp = Date.parse(saved);
            if (saved && !Number.isFinite(timestamp)) return;
            var local = document.createElement('input');
            local.type = 'text';
            local.className = 'adm-input adm-input-calendar';
            local.size = 22;
            local.placeholder = 'ДД.ММ.ГГГГ ЧЧ:ММ';
            local.setAttribute('aria-label', 'Дата и время мероприятия');
            var initial = saved ? wallTime(timestamp, offsetAt(formatterFor(savedZone), timestamp)) : '';
            local.value = initial.replace(/^(\d{4})-(\d\d)-(\d\d)T(.+)$/, '$3.$2.$1 $4');

            function sync() {
                local.setCustomValidity('');
                var text = local.value.trim();
                var parts = text.match(/^(\d{2})\.(\d{2})\.(\d{4})(?: (\d{2}):(\d{2})(?::(\d{2}))?)?$/);
                var time = parts ? parts[3] + '-' + parts[2] + '-' + parts[1] + 'T'
                    + (parts[4] || '00') + ':' + (parts[5] || '00') + ':' + (parts[6] || '00') : '';
                if (text && (!time || !Number.isFinite(Date.parse(time + 'Z'))
                    || new Date(time + 'Z').toISOString().slice(0, 19) !== time)) {
                    local.setCustomValidity('Введите дату и время в формате ДД.ММ.ГГГГ ЧЧ:ММ.');
                    raw.value = text;
                    return;
                }
                if (!time || (time === initial && zone.value === savedZone)) {
                    raw.value = time ? saved : '';
                    return;
                }
                var utc = Date.parse(time + 'Z');
                var formatter = formatterFor(zone.value);
                // Вблизи перевода часов проверяем оба смещения. При повторе часа выбираем первое вхождение.
                var candidates = [-86400000, 0, 86400000].map(function (delta) {
                    return time + offsetAt(formatter, utc + delta);
                }).filter(function (candidate) {
                    var instant = Date.parse(candidate);
                    return wallTime(instant, offsetAt(formatter, instant)) === time;
                }).sort(function (a, b) { return Date.parse(a) - Date.parse(b); });
                raw.value = candidates[0] || time;
                if (!candidates.length) {
                    local.setCustomValidity('В этом часовом поясе такого времени нет. Выберите другое время.');
                }
            }

            local.addEventListener('input', sync);
            local.addEventListener('change', sync);
            raw.type = 'hidden';
            var wrap = document.createElement('span');
            wrap.className = 'adm-input-wrap adm-input-wrap-calendar';
            var button = document.createElement('button');
            button.type = 'button';
            button.className = 'adm-calendar-icon';
            button.title = 'Выбрать дату и время';
            var picker;
            button.addEventListener('click', function () {
                if (!picker) {
                    picker = new BX.UI.DatePicker.DatePicker({
                        targetNode: local, inputField: local, enableTime: true, useInputEvents: false,
                        dateFormat: 'd.m.Y H:i:s', allowSeconds: true, amPmMode: false,
                        events: { onSelectChange: function () { queueMicrotask(sync); } }
                    });
                }
                picker.show();
            });
            wrap.append(local, button);
            container.append(wrap);
        });
    }

    function start() {
        initialize(document);
        document.addEventListener('change', function (event) {
            if (event.target.matches('[data-eventhub-zone]')) {
                event.target.form.querySelectorAll('[data-eventhub-time] .adm-input-calendar').forEach(function (input) {
                    input.dispatchEvent(new Event('input'));
                });
            }
        });
        new MutationObserver(function (changes) {
            if (changes.some(function (change) {
                return Array.from(change.addedNodes).some(function (node) {
                    return node.nodeType === 1 && (node.matches('[data-eventhub-time], [data-eventhub-zone]') ||
                        node.querySelector('[data-eventhub-time], [data-eventhub-zone]'));
                });
            })) initialize(document);
        }).observe(document.body, { childList: true, subtree: true });
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
    else start();
})();
