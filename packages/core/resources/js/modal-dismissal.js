/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

document.addEventListener('alpine:init', () => {
    // Alpine Focus in Livewire 4.4.13 can activate a trap after it was released.
    // For these autofocus dialogs, finish an early Escape as focus arrives so
    // Filament releases the active trap and restores the original trigger (#41).
    Alpine.directive('kitsune-modal-dismissal', (panel, { modifiers }, { evaluate, cleanup }) => {
        const modal = panel.closest('[data-fi-modal-id]');
        if (!modal) return;

        if (modifiers.includes('bulk')) {
            // Filament still captures Escape on the trigger while its menu fades (#41).
            // isClosing stays set until the next open, so require a still-expanded menu.
            // Finish Alpine 3.17.6's leave transition with its cleanup intact. Hiding
            // the panel ourselves would leave the menu unable to reopen immediately.
            const finishMenu = event => {
                if (event.detail?.id !== modal.dataset.fiModalId) return;
                const trigger = document.activeElement;
                if (!trigger?.matches('.fi-ac-btn-group[aria-haspopup="menu"][aria-expanded="true"]')) return;
                const dropdown = trigger.closest('.fi-dropdown');
                if (!dropdown || !Alpine.$data(dropdown)?.isClosing) return;
                const menu = document.getElementById(trigger.getAttribute('aria-controls'));
                if (menu?.closest('.fi-dropdown') !== dropdown || !menu.matches('.fi-dropdown-panel[role="menu"]')) return;
                menu._x_transitioning?.finish?.();
            };
            document.addEventListener('x-modal-opened', finishMenu);
            cleanup(() => document.removeEventListener('x-modal-opened', finishMenu));
        }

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
