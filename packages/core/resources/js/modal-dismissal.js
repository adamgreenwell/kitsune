/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

document.addEventListener('alpine:init', () => {
    // Alpine Focus in Livewire 4.4.13 can activate a trap after it was released.
    // For these autofocus dialogs, finish an early Escape as focus arrives so
    // Filament releases the active trap and restores the original trigger (#41).
    Alpine.directive('kitsune-modal-dismissal', (panel, _directive, { evaluate, cleanup }) => {
        const modal = panel.closest('[data-fi-modal-id]');
        if (!modal) return;

        let timeout;
        const reset = () => {
            clearTimeout(timeout);
            timeout = undefined;
            panel.removeEventListener('focusin', finish);
        };
        const finish = () => {
            reset();
            if (panel.isConnected && evaluate('isOpen && isTopmost()')) evaluate('close()');
        };
        const dismiss = (event) => {
            if (event.target !== panel || event.detail?.id !== modal.dataset.fiModalId) return;
            if (panel.contains(document.activeElement) || !evaluate('isOpen && isTrapActive && isTopmost()')) return;

            event.stopPropagation();
            if (timeout !== undefined) return;
            panel.addEventListener('focusin', finish);
            // Escape must still close the dialog if autofocus never arrives.
            timeout = setTimeout(finish, 150);
        };

        panel.addEventListener('close-modal', dismiss);
        modal.addEventListener('modal-closed', reset);
        cleanup(() => {
            reset();
            modal.removeEventListener('modal-closed', reset);
            panel.removeEventListener('close-modal', dismiss);
        });
    });
});
