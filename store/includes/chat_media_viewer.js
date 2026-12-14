(function () {
    window.openChatMediaViewer = function (url, type) {
        const existing = document.getElementById('chatMediaViewer');
        if (existing) existing.remove();

        const previousOverflow = document.body.style.overflow;
        const overlay = document.createElement('div');
        overlay.id = 'chatMediaViewer';
        overlay.setAttribute('role', 'dialog');
        overlay.setAttribute('aria-modal', 'true');
        overlay.setAttribute('aria-label', type === 'video' ? 'Video viewer' : 'Image viewer');
        overlay.style.cssText = 'position:fixed; inset:0; z-index:1000000; width:100%; height:100vh; height:100dvh; box-sizing:border-box; display:flex; align-items:center; justify-content:center; overflow:auto; overscroll-behavior:contain; -webkit-overflow-scrolling:touch; padding:calc(64px + env(safe-area-inset-top, 0px)) calc(12px + env(safe-area-inset-right, 0px)) calc(16px + env(safe-area-inset-bottom, 0px)) calc(12px + env(safe-area-inset-left, 0px)); background:rgba(0,0,0,.96);';

        const closeButton = document.createElement('button');
        closeButton.type = 'button';
        closeButton.setAttribute('aria-label', 'Close media viewer');
        closeButton.title = 'Close';
        closeButton.innerHTML = '<i class="fas fa-times"></i>';
        closeButton.style.cssText = 'position:fixed; top:calc(10px + env(safe-area-inset-top, 0px)); right:calc(12px + env(safe-area-inset-right, 0px)); z-index:1; width:44px; height:44px; border:1px solid rgba(255,255,255,.3); border-radius:50%; background:rgba(32,32,32,.88); color:#fff; font-size:18px; cursor:pointer; touch-action:manipulation;';

        let media;
        if (type === 'video') {
            media = document.createElement('video');
            media.controls = true;
            media.autoplay = true;
            media.playsInline = true;
            media.preload = 'metadata';
            media.style.cssText = 'display:block; max-width:100%; max-height:100%; width:auto; height:auto; object-fit:contain; border-radius:6px; background:#000;';
        } else {
            media = document.createElement('img');
            media.alt = 'Chat attachment';
            media.style.cssText = 'display:block; max-width:100%; max-height:100%; width:auto; height:auto; object-fit:contain;';
        }
        media.src = url;

        const close = function () {
            if (media.tagName === 'VIDEO') {
                media.pause();
                media.removeAttribute('src');
                media.load();
            }
            document.removeEventListener('keydown', onKeyDown);
            overlay.remove();
            document.body.style.overflow = previousOverflow;
        };
        const onKeyDown = function (event) {
            if (event.key === 'Escape') close();
        };

        closeButton.addEventListener('click', close);
        overlay.addEventListener('click', function (event) {
            if (event.target === overlay) close();
        });
        overlay.appendChild(closeButton);
        overlay.appendChild(media);
        document.body.appendChild(overlay);
        document.body.style.overflow = 'hidden';
        document.addEventListener('keydown', onKeyDown);
        closeButton.focus();
    };
})();
