import { defineConfig } from "vite";
import symfonyPlugin from "vite-plugin-symfony";

export default defineConfig({
    plugins: [
        symfonyPlugin(),
    ],
    build: {
        sourcemap: true,
        rollupOptions: {
            input: {
                app: "./assets/app.js",
                submodulePost: "./assets/styles/post.scss"
            },
        }
    },
});
