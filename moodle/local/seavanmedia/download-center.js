(function() {
    function init() {
        const form = document.querySelector('.sa-dl-selection');
        if (!form) {
            return;
        }
        const inputs = Array.from(form.querySelectorAll('input[name="files[]"]'));
        const buttons = Array.from(form.querySelectorAll('[data-select-folder]'));
        const zip = form.querySelector('[data-selected-zip]');
        const parts = form.querySelector('[data-selected-parts]');
        const clear = form.querySelector('[data-clear-selection]');
        const status = form.querySelector('[data-selection-status]');
        const format = new Intl.NumberFormat('fa-IR', {maximumFractionDigits: 1});
        const folders = new Map(buttons.map(button => [button,
            Array.from(button.closest('details').querySelectorAll('input[name="files[]"]'))]));
        const size = value => {
            const exponent = value > 0 ? Math.min(3, Math.floor(Math.log(value) / Math.log(1024))) : 0;
            return format.format(value / Math.pow(1024, exponent)) + ' ' + ['بایت', 'کیبی‌بایت', 'میبی‌بایت', 'گیبی‌بایت'][exponent];
        };
        const refresh = () => {
            const selected = inputs.filter(input => input.checked);
            const count = selected.length;
            const bytes = selected.reduce((total, input) => total + Number(input.dataset.size), 0);
            const tooMany = count > Number(form.dataset.maxFiles);
            const tooLarge = bytes > Number(form.dataset.maxBytes);
            status.textContent = count ? format.format(count) + ' فایل انتخاب شد · ' + size(bytes) :
                'فایل‌های دلخواه را انتخاب کنید.';
            if (tooMany) {
                status.textContent += ' · حداکثر ' + format.format(Number(form.dataset.maxFiles)) + ' فایل در هر انتخاب';
            } else if (tooLarge) {
                status.textContent += ' · برای این حجم، فایل‌های منتخب را تقسیم کنید.';
            }
            zip.disabled = count === 0 || tooMany || tooLarge;
            parts.disabled = count === 0 || tooMany;
            clear.hidden = count === 0;
            for (const [button, entries] of folders) {
                const filled = entries.every(input => input.checked);
                button.setAttribute('aria-pressed', String(filled));
                button.textContent = filled ? 'برداشتن انتخاب این بخش' : 'انتخاب فایل‌های این بخش';
            }
        };
        for (const [button, entries] of folders) {
            button.hidden = false;
            button.addEventListener('click', () => {
                const activate = !entries.every(input => input.checked);
                entries.forEach(input => { input.checked = activate; });
                refresh();
            });
        }
        clear.addEventListener('click', () => {
            inputs.forEach(input => { input.checked = false; });
            refresh();
        });
        form.addEventListener('change', refresh);
        window.addEventListener('pageshow', refresh);
        refresh();
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init, {once: true});
    } else {
        init();
    }
})();
