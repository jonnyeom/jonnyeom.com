import { startStimulusApp, registerControllers } from "vite-plugin-symfony/stimulus/helpers"
import { registerReactControllerComponents } from "vite-plugin-symfony/stimulus/helpers/react"
import { listenForLiveErrors } from "./live_errors.js"

registerReactControllerComponents(import.meta.glob(['./react/controllers/**/*.{js,jsx}', '!**/*.test.*']));

const app = startStimulusApp();
registerControllers(
    app,
    import.meta.glob(
        "./controllers/*_controller.js",
        {
            query: "?stimulus",
            eager: true,
        },
    ),
);

// Clear a live component's loading state after a failed request too (see live_errors.js).
listenForLiveErrors();
