/**
 * Craft runs Escape for its top UI layer from `body`, before Plugin Kit's dialogs see it on `document`. In a slideout
 * or Live Preview that layer belongs to the slideout, so Escape closed it along with the dialog. Give the open dialog
 * its own layer whose Escape does nothing, and leave closing to Plugin Kit, as on a full page. Like the layers of
 * Craft's own modals, it doesn't pass other shortcuts down, so Ctrl/Cmd+S can't save and close a slideout from under
 * an open dialog. Returns a function that removes the layer.
 *
 * This works around Plugin Kit's `pk-dialog` not registering a Craft UI layer. Check it again, or remove it, when a
 * Plugin Kit update changes how dialogs handle Escape.
 */
export const addDialogUiLayer = (dialog: HTMLElement): (() => void) => {
    const manager = typeof Garnish === 'undefined' ? null : Garnish.uiLayerManager;

    if (!manager) {
        return () => {};
    }

    manager.addLayer(dialog);
    manager.registerShortcut(Garnish.ESC_KEY, () => {});

    let removed = false;

    return () => {
        if (!removed) {
            removed = true;
            manager.removeLayer(dialog);
        }
    };
};
