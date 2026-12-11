<div id="app-hint-dialog"
        class="app-dialog-backdrop fixed inset-0 z-[100] hidden items-center justify-center p-4 backdrop-blur-sm"
        role="dialog" aria-modal="true" aria-labelledby="app-hint-title">
        <div class="app-dialog-panel w-[calc(100%-2rem)] max-w-md overflow-hidden">
            <div class="app-dialog-header border-b px-5 py-4">
                <h2 id="app-hint-title" class="app-dialog-title text-lg font-bold">Petunjuk</h2>
            </div>
            <div class="px-5 py-5">
                <p id="app-hint-message" class="app-dialog-message text-base leading-relaxed"></p>
            </div>
            <div class="app-dialog-actions flex justify-end gap-2 border-t px-5 py-4"><button type="button"
                    id="app-hint-close" class="ui-btn ui-btn-primary">Mengerti</button></div>
        </div>
    </div>
    <script>
        (() => {
            const hintDialog = document.getElementById('app-hint-dialog');
            const hintTitle = document.getElementById('app-hint-title');
            const hintMessage = document.getElementById('app-hint-message');
            const hintClose = document.getElementById('app-hint-close');
            const closeHint = () => {
                hintDialog?.classList.add('hidden');
                hintDialog?.classList.remove('flex');
            };
            document.addEventListener('click', (event) => {
                const button = event.target.closest('[data-hint-button]');
                if (!button || !hintDialog) return;
                hintTitle.textContent = button.dataset.hintTitle || 'Petunjuk';
                hintMessage.textContent = button.dataset.hintText || '';
                hintDialog.classList.remove('hidden');
                hintDialog.classList.add('flex');
                hintClose?.focus();
            });
            hintClose?.addEventListener('click', closeHint);
            hintDialog?.addEventListener('click', (event) => {
                if (event.target === hintDialog) closeHint();
            });
            document.addEventListener('keydown', (event) => {
                if (event.key === 'Escape' && !hintDialog?.classList.contains('hidden')) closeHint();
            });
        })();
    </script>
