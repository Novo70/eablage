// Benachrichtigungen können nachträglich erscheinen oder ihren Text wechseln.
(() => {
    function addCloseButton(message) {
        if (message.querySelector(':scope > .ea-alert-close')) return;
        const close = document.createElement('button');
        close.type = 'button';
        close.className = 'ea-alert-close';
        close.setAttribute('aria-label', 'Meldung schließen');
        close.title = 'Meldung schließen';
        close.textContent = '×';
        close.addEventListener('click', () => { message.hidden = true; });
        message.classList.add('ea-alert-dismissible');
        message.append(close);
    }

    document.querySelectorAll('.alert').forEach(addCloseButton);
    new MutationObserver(changes => {
        for (const change of changes) {
            if (change.target.matches('.alert')) addCloseButton(change.target);
            for (const node of change.addedNodes) {
                if (!(node instanceof Element)) continue;
                if (node.matches('.alert')) addCloseButton(node);
                node.querySelectorAll('.alert').forEach(addCloseButton);
            }
        }
    }).observe(document.body, { childList: true, subtree: true });
})();
