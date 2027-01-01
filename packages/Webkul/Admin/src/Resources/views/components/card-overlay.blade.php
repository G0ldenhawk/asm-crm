<script>
(() => {
    if (window !== window.top) return;
    const patterns = [@json(route('admin.leads.view', '__CARD_ID__')), @json(route('admin.contacts.persons.view', '__CARD_ID__'))].map(value => {
        const path = new URL(value, location.href).pathname;
        const [prefix, suffix] = path.split('__CARD_ID__');
        return { prefix, suffix };
    });
    function isCard(link) {
        if (!link || link.origin !== location.origin) return false;
        return patterns.some(({prefix, suffix}) => link.pathname.startsWith(prefix) && link.pathname.endsWith(suffix) && /^\d+$/.test(link.pathname.slice(prefix.length, suffix ? -suffix.length : undefined)));
    }
    window.crmCardOverlay = true;
    document.addEventListener('click', event => {
        if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        const link = event.target.closest('a[href]');
        if (!link || link.hasAttribute('download') || (link.target && link.target !== '_self') || !isCard(link)) return;
        event.preventDefault();
        const focus = document.activeElement;
        const dialog = document.createElement('dialog');
        dialog.setAttribute('aria-label', 'Карточка клиента');
        dialog.style.cssText = 'position:fixed;inset:0;width:calc(100vw - 32px);max-width:1500px;height:calc(100dvh - 32px);max-height:none;padding:0;border:0;border-radius:12px;overflow:hidden;box-shadow:0 12px 60px #0008;background:white';
        const close = document.createElement('button');
        close.type = 'button'; close.textContent = '×'; close.setAttribute('aria-label', 'Закрыть карточку');
        close.style.cssText = 'position:absolute;top:8px;right:12px;z-index:2;width:40px;height:40px;font-size:30px;line-height:1;border-radius:50%;background:white;color:#222;border:1px solid #ccc;cursor:pointer';
        const frame = document.createElement('iframe');
        frame.title = 'Карточка клиента'; frame.style.cssText = 'width:100%;height:100%;border:0;display:block';
        frame.src = link.href;
        dialog.append(close, frame); document.body.append(dialog);
        close.addEventListener('click', () => dialog.close());
        dialog.addEventListener('click', e => { if (e.target === dialog) dialog.close(); });
        dialog.addEventListener('close', () => { dialog.remove(); if (focus && focus.isConnected) focus.focus({preventScroll:true}); });
        frame.addEventListener('load', () => {
            try {
                const doc = frame.contentDocument;
                doc.addEventListener('keydown', e => { if (e.key === 'Escape' && !e.defaultPrevented) { e.preventDefault(); dialog.close(); } });
                // Non-card destinations cannot be framed under the CRM security policy.
                // Open them normally in a new tab and keep the original board intact.
                doc.addEventListener('click', e => {
                    const anchor = e.target.closest('a[href]');
                    if (!anchor || anchor.hasAttribute('download') || (anchor.target && anchor.target !== '_self')) return;
                    if (anchor.origin === location.origin && !isCard(anchor)) {
                        anchor.target = '_blank';
                        anchor.rel = 'noopener noreferrer';
                    }
                }, true);
            } catch (_) {}
        });
        dialog.showModal();
        close.focus({preventScroll:true});
    });
})();
</script>
