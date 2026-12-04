<script>
    (function () {
        function cssEscape(value) {
            if (window.CSS && CSS.escape) return CSS.escape(value);
            return String(value).replace(/"/g, '\\"');
        }

        function meaningful(data) {
            return Object.keys(data).some(function (key) {
                if (key === '_token' || key === '_method' || key === 'entry_type' || key === 'entry_date' || key === 'title' || key === 'note_template' || key === 'attachment' || key === 'slot') {
                    return false;
                }
                var value = String(data[key] || '').trim();
                return value !== '' && value !== '1.';
            });
        }

        function collect(form) {
            var data = {};
            if (window.PractisNoteRich) {
                form.querySelectorAll('#journal-structured-fields').forEach(function (host) {
                    window.PractisNoteRich.syncHost(host);
                });
            }
            form.querySelectorAll('input, textarea, select').forEach(function (el) {
                if (!el.name || el.type === 'file' || el.type === 'password' || el.type === 'submit' || el.type === 'button') return;
                if ((el.type === 'checkbox' || el.type === 'radio') && !el.checked) return;
                data[el.name] = el.value;
            });
            return data;
        }

        function applyField(form, name, value) {
            var nodes = form.querySelectorAll('[name="' + cssEscape(name) + '"]');
            nodes.forEach(function (el) {
                if (el.type === 'radio' || el.type === 'checkbox') {
                    el.checked = el.value === value;
                    return;
                }
                el.value = value;
            });
            var match = /^fields\[(.+)\]$/.exec(name);
            if (!match || !window.PractisNoteRich) return;
            form.querySelectorAll('[data-rich-field]').forEach(function (rich) {
                if (rich.getAttribute('data-field-key') !== match[1]) return;
                rich.innerHTML = window.PractisNoteRich.storageToHtml(value);
            });
        }

        function snapshot(form) {
            return JSON.stringify(collect(form));
        }

        document.querySelectorAll('form[data-note-draft]').forEach(function (form) {
            if (form.getAttribute('data-draft-bound') === '1') return;
            form.setAttribute('data-draft-bound', '1');
            var key = 'pb-note:' + form.getAttribute('data-note-draft');
            var url = form.getAttribute('data-draft-url') || '';
            var statusBox = form.querySelector('[data-note-draft-status]');
            var statusLabel = form.querySelector('[data-note-draft-label]');
            var statusHint = form.querySelector('[data-note-draft-hint]');
            var timer = null;
            var retryTimer = null;
            var generation = 0;
            var attempt = 0;
            var stopped = false;
            var inflight = null;

            function showStatus(stored) {
                if (!statusBox || !statusLabel || !statusHint) return;
                var commit = form.getAttribute('data-draft-commit') || 'Save';
                statusBox.hidden = false;
                if (stored) {
                    statusLabel.textContent = 'Draft stored';
                    statusLabel.style.color = '#0f172a';
                    statusHint.textContent = 'Not a saved consult note until you press ' + commit + '.';
                    return;
                }
                statusLabel.textContent = 'Unsaved';
                statusLabel.style.color = '#92400e';
                statusHint.textContent = 'Not stored yet. Keep this chart open.';
            }

            function hideStatus() {
                if (statusBox) statusBox.hidden = true;
            }

            function saveLocal() {
                var data = collect(form);
                try {
                    if (!meaningful(data)) {
                        sessionStorage.removeItem(key);
                        return;
                    }
                    sessionStorage.setItem(key, JSON.stringify(data));
                } catch (e) {}
            }

            function requestBody() {
                var data = collect(form);
                var fields = {};
                Object.keys(data).forEach(function (name) {
                    var match = /^fields\[(.+)\]$/.exec(name);
                    if (match) fields[match[1]] = data[name];
                });
                return {
                    slot: form.getAttribute('data-draft-slot') || 'new',
                    entry_date: data.entry_date || '',
                    title: data.title || '',
                    body: data.body || '',
                    note_template: data.note_template || '',
                    fields: fields
                };
            }

            function send(gen) {
                if (stopped || !url || gen !== generation) return;
                clearTimeout(retryTimer);
                saveLocal();
                var posted = JSON.stringify(requestBody());
                if (inflight) inflight.abort();
                var ctrl = new AbortController();
                inflight = ctrl;
                var tokenMeta = document.querySelector('meta[name="csrf-token"]');
                fetch(url, {
                    method: 'POST',
                    credentials: 'same-origin',
                    signal: ctrl.signal,
                    headers: {
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': tokenMeta ? (tokenMeta.getAttribute('content') || '') : ''
                    },
                    body: posted
                }).then(function (res) {
                    if (!res.ok) throw new Error('draft');
                    return res.json();
                }).then(function (result) {
                    if (ctrl !== inflight || gen !== generation || stopped) return;
                    inflight = null;
                    if (!result || result.ok !== true || typeof result.stored !== 'boolean') throw new Error('draft');
                    if (JSON.stringify(requestBody()) !== posted) {
                        showStatus(false);
                        if (!timer) {
                            generation += 1;
                            var next = generation;
                            attempt = 0;
                            timer = setTimeout(function () { send(next); }, 400);
                        }
                        return;
                    }
                    attempt = 0;
                    if (result.stored && meaningful(collect(form))) showStatus(true);
                    else hideStatus();
                }).catch(function (err) {
                    if (err && err.name === 'AbortError') return;
                    if (gen !== generation || stopped) return;
                    inflight = null;
                    showStatus(false);
                    var wait = Math.min(15000, 1000 * Math.pow(2, attempt));
                    attempt += 1;
                    retryTimer = setTimeout(function () { send(gen); }, wait);
                });
            }

            function schedule() {
                if (stopped) return;
                generation += 1;
                var gen = generation;
                attempt = 0;
                showStatus(false);
                saveLocal();
                clearTimeout(timer);
                clearTimeout(retryTimer);
                timer = setTimeout(function () { send(gen); }, 400);
            }

            function restore() {
                if (form.getAttribute('data-note-draft-hold') === '1') return 'hold';
                var raw = null;
                try { raw = sessionStorage.getItem(key); } catch (e) { return 'none'; }
                if (!raw) return 'none';
                var data = null;
                try { data = JSON.parse(raw); } catch (e) { return 'none'; }
                if (!data || !meaningful(data)) return 'none';

                var before = snapshot(form);
                var template = form.querySelector('[name="note_template"]');
                if (template && data.note_template && template.value !== data.note_template) {
                    template.value = data.note_template;
                    template.dispatchEvent(new Event('change', { bubbles: true }));
                }
                Object.keys(data).forEach(function (name) {
                    if (name === 'note_template' || name === '_token' || name === '_method') return;
                    applyField(form, name, data[name]);
                });
                if (window.PractisNoteRich) {
                    form.querySelectorAll('#journal-structured-fields').forEach(function (host) {
                        window.PractisNoteRich.syncHost(host);
                    });
                }
                if (snapshot(form) === before) return 'same';
                document.dispatchEvent(new CustomEvent('note-draft-restored'));
                return 'changed';
            }

            form.addEventListener('input', function () {
                schedule();
            });
            form.addEventListener('change', function () {
                schedule();
            });
            form.addEventListener('focusout', function () {
                if (stopped) return;
                saveLocal();
            });
            form.addEventListener('submit', function () {
                stopped = true;
                clearTimeout(timer);
                clearTimeout(retryTimer);
                if (inflight) inflight.abort();
            });
            window.addEventListener('online', function () {
                if (stopped || !url || !statusBox || statusBox.hidden) return;
                if (!statusLabel || statusLabel.textContent !== 'Unsaved') return;
                generation += 1;
                send(generation);
            });

            var restored = restore();
            if (restored === 'hold' || restored === 'changed') {
                generation += 1;
                showStatus(false);
                saveLocal();
                send(generation);
            } else if (restored === 'same' && form.getAttribute('data-draft-stored') === '1') {
                showStatus(true);
            } else if (form.getAttribute('data-draft-stored') === '1') {
                showStatus(true);
            }
        });
    })();
</script>
