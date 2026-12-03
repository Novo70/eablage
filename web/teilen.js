'use strict';

document.getElementById('ea-share-close')?.addEventListener('click', () => {
    document.getElementById('ea-share-panel').hidden = true;
    const hinweis = document.getElementById('ea-share-closed');
    hinweis.hidden = false;
    hinweis.focus();
    window.close();
});
