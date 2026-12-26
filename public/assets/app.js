'use strict';
document.addEventListener('click', (ev) => {
    const t = ev.target.closest('[data-copy], [data-copy-from], [data-toggle], [data-confirm], [data-scope], [data-check-all]');
    if (!t) return;

    if (t.matches('[data-copy], [data-copy-from]')) {
        const text = t.dataset.copy ?? document.querySelector(t.dataset.copyFrom)?.textContent ?? '';
        if (!text || text === '–') return;
        navigator.clipboard?.writeText(text.trim()).then(() => {
            const old = t.textContent;
            t.classList.add('done');
            t.textContent = '✓';
            setTimeout(() => { t.classList.remove('done'); t.textContent = old; }, 1200);
        });
        return;
    }
    if (t.dataset.toggle) {
        document.getElementById(t.dataset.toggle)?.classList.toggle('open');
        return;
    }
    if (t.dataset.checkAll) {
        document.querySelectorAll('input[name="' + t.dataset.checkAll + '"]').forEach((c) => { c.checked = t.checked; });
        return;
    }
    if (t.dataset.scope && t.form) {
        t.form.querySelector('[name=scope]').value = t.dataset.scope;
    }
    if (t.dataset.confirm && !window.confirm(t.dataset.confirm)) {
        ev.preventDefault();
    }
});

// Format selection: show/hide the custom name field
document.querySelectorAll('[data-format-select]').forEach((sel) => {
    const box = document.querySelector('[data-custom-local]');
    const upd = () => { if (box) box.hidden = sel.value !== 'custom'; };
    sel.addEventListener('change', upd);
    upd();
});

// "Send via alias": build alias+recipient=domain.tld@aliasdomain
document.querySelectorAll('[data-sendfrom-input]').forEach((inp) => {
    const out = document.querySelector('[data-sendfrom-output]');
    inp.addEventListener('input', () => {
        const v = inp.value.trim().toLowerCase();
        const at = v.lastIndexOf('@');
        out.textContent = at > 0 && at < v.length - 1
            ? inp.dataset.local + '+' + v.slice(0, at) + '=' + v.slice(at + 1) + '@' + inp.dataset.domain
            : '–';
    });
});
