type PkDialogElement = HTMLElement & { updateComplete?: Promise<unknown> };

/**
 * A preview is modal, so nothing behind it should take focus. WebKit still lets Tab and Shift-Tab into Browse videos
 * behind it. Taking the `tabindex` off the `<dialog>` in Plugin Kit's `pk-dialog` stops only Tab, so make that dialog
 * inert while the preview is open. Call this once the preview is set to open. Returns a function that undoes it.
 *
 * Remove this when a Plugin Kit update keeps focus out of the dialog behind. Check Shift-Tab too.
 */
export const blockDialogBehind = (preview: PkDialogElement): (() => void) => {
    const behind = preview.parentElement?.querySelector('.vp-explorer-dialog')?.shadowRoot?.querySelector('dialog');
    let closed = false;

    if (!behind) {
        return () => {};
    }

    // As it opens, the preview notes which video has focus, to go back to. Being inert would take that focus away first.
    void Promise.resolve(preview.updateComplete).then(() => {
        if (!closed) {
            behind.inert = true;
        }
    });

    return () => {
        closed = true;
        behind.inert = false;
    };
};
