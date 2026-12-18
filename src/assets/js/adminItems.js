// The catalogue's delete and restore (admin/items.php). Everything works without it, as plain forms; this adds:
// "Vælg alle", the selection count on the buttons (disabled with nothing ticked), the delete confirmation as a modal
// dialog filled from the ticked rows (count, names, Annuller, and the typed number above data-typed-above items),
// and a toast that closes itself after 10 s unless the pointer or focus is in it.
document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('.items-form').forEach((form) => {
        const boxes = [...form.querySelectorAll('input[name="ids[]"]')];
        const all = form.querySelector('[data-select-all]');
        const buttons = form.querySelectorAll('[data-needs-selection]');
        const ticked = () => boxes.filter((box) => box.checked);

        const sync = () => {
            const count = ticked().length;
            buttons.forEach((button) => {
                button.disabled = count === 0;
                const label = button.querySelector('[data-selection-count]');
                if (label) label.textContent = count ? ` (${count})` : '';
            });
            if (all) {
                all.checked = count > 0 && count === boxes.length;
                all.indeterminate = count > 0 && count < boxes.length;
            }
        };
        if (all) {
            all.hidden = false;
            all.addEventListener('change', () => {
                boxes.forEach((box) => { box.checked = all.checked; });
                sync();
            });
        }
        form.addEventListener('change', (event) => {
            if (event.target !== all) sync();
        });
        sync();
    });

    const form = document.getElementById('items-form');
    const dialog = document.getElementById('delete-dialog');
    if (form && dialog) {
        const opener = form.querySelector('[data-delete-open]');
        const typed = dialog.querySelector('[data-typed]');
        const typedInput = typed.querySelector('input');
        const confirmButton = dialog.querySelector('[data-dialog-confirm]');
        const ticked = () => [...form.querySelectorAll('input[name="ids[]"]:checked')];

        const updateConfirm = () => {
            confirmButton.disabled = !typedInput.disabled && typedInput.value.trim() !== String(ticked().length);
        };
        const fill = () => {
            const items = ticked();
            const count = items.length;
            dialog.querySelector('[data-dialog-title]').textContent = count === 1 ? 'Slet 1 vare?' : `Slet ${count} varer?`;
            dialog.querySelector('[data-dialog-list]').replaceChildren(...items.map((box) => {
                const li = document.createElement('li');
                li.textContent = box.dataset.name; // textContent, so a name is never read as HTML
                return li;
            }));
            const needsTyped = count > Number(dialog.dataset.typedAbove);
            typed.hidden = !needsTyped;
            typedInput.disabled = !needsTyped;
            typedInput.required = needsTyped;
            typed.querySelector('[data-typed-count]').textContent = String(count);
            updateConfirm();
        };
        const open = () => {
            typedInput.value = '';
            fill();
            dialog.showModal();
            (typedInput.disabled ? dialog.querySelector('[data-dialog-cancel]') : typedInput).focus();
        };

        opener.addEventListener('click', (event) => {
            event.preventDefault();
            if (ticked().length) open();
        });
        typedInput.addEventListener('input', updateConfirm);
        // Enter in the number field would press the form's first button ("Slet varer"), which only reopens the dialog
        typedInput.addEventListener('keydown', (event) => {
            if (event.key !== 'Enter') return;
            event.preventDefault();
            if (!confirmButton.disabled) confirmButton.click();
        });
        dialog.querySelector('[data-dialog-cancel]').addEventListener('click', (event) => {
            event.preventDefault();
            dialog.close();
            opener.focus();
        });
        // The server showed the dialog (no-JS step or a wrong number): make it the modal one
        if (dialog.open) {
            const value = typedInput.value;
            dialog.close();
            open();
            typedInput.value = value;
            updateConfirm();
        }
    }

    const toast = document.querySelector('[data-toast]');
    if (toast) {
        const close = toast.querySelector('[data-toast-close]');
        let timer;
        const hide = () => { toast.hidden = true; };
        const start = () => {
            clearTimeout(timer);
            timer = setTimeout(hide, 10000);
        };
        const paused = () => toast.matches(':hover, :focus-within');
        close.hidden = false;
        close.addEventListener('click', hide);
        toast.addEventListener('mouseleave', () => { if (!paused()) start(); });
        toast.addEventListener('focusout', () => setTimeout(() => { if (!paused()) start(); }));
        toast.addEventListener('mouseenter', () => clearTimeout(timer));
        toast.addEventListener('focusin', () => clearTimeout(timer));
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && !document.querySelector('dialog[open]')) hide();
        });
        start();
    }
});
