/**
 * Craft lightswitches announce changes with a jQuery `change` event only, which Plugin Kit's unsaved-changes watch
 * on the connect row doesn't hear. Pass each one on as a native `input` event on the lightswitch's hidden input, so
 * a toggled setting also asks for a save before Connect or Disconnect.
 */
export const forwardLightswitchChanges = ($) => {
    $?.(document).on('change', '.lightswitch', (event) => {
        event.currentTarget.querySelector('input')?.dispatchEvent(new Event('input'));
    });
};
