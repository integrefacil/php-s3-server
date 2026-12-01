// Small progressive enhancement layer. No inline handlers, so the panel can
// run under a strict Content-Security-Policy.
(() => {
    document.addEventListener('click', (event) => {
        const toggle = event.target.closest('[data-sidebar-toggle]');
        if (toggle) {
            const sidebar = document.getElementById('sidebar');
            if (sidebar && typeof sidebar.toggle === 'function') {
                sidebar.toggle();
            }
        }

        const copy = event.target.closest('[data-copy]');
        if (copy) {
            const value = copy.getAttribute('data-copy') || '';
            if (navigator.clipboard) {
                navigator.clipboard.writeText(value).then(() => {
                    const previous = copy.textContent;
                    copy.textContent = 'Copied';
                    setTimeout(() => {
                        copy.textContent = previous;
                    }, 2000);
                }).catch(() => {});
            }
        }
    });

    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement)) {
            return;
        }
        const message = form.getAttribute('data-confirm');
        if (message && !window.confirm(message)) {
            event.preventDefault();
        }
    });
})();
