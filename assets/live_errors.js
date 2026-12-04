/**
 * Live components: a failed request (e.g. a Reset that outlasts a proxy timeout and gets a 504) leaves the
 * loading state on, as Live Component only clears it after a successful render: the buttons kept
 * spinning until the page was reloaded. Clears it after an error too; the error itself is still shown.
 */
// live:connect fires on every reconnect of the same component: hook each once.
const hooked = new WeakSet();

export const finishLoadingOnError = (component) => {
    if (hooked.has(component)) {
        return;
    }
    hooked.add(component);
    component.on('response:error', () => {
        component.hooks.triggerHook('loading.state:finished', component.element);
    });
};

export const listenForLiveErrors = (target = document) => {
    target.addEventListener('live:connect', (event) => finishLoadingOnError(event.detail.component));
};
