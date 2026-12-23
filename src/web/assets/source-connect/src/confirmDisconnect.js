/**
 * Plugin Kit's OAuth connect row disconnects on a single click. Ask first, with the row's own message. This listens
 * while the click is on its way down, so a declined one never reaches the button.
 */
export const confirmDisconnect = (root) => {
    root.addEventListener('click', (event) => {
        const row = event.target?.closest?.('pk-connect-oauth[connected][data-confirm-disconnect]');

        if (!row || !event.target.closest('.pk-connect__action') || window.confirm(row.dataset.confirmDisconnect)) {
            return;
        }

        event.preventDefault();
        event.stopImmediatePropagation();
    }, true);
};
