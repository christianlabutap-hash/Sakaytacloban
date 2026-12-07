/*
 * Laravel's default Vite configuration.
 *
 * The prototype serves its hand-written CSS/JS directly from public/, so no
 * Vite build is required to run the app. This file is kept for the skeleton's
 * optional asset pipeline.
 */

import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js'],
            refresh: true,
        }),
        tailwindcss(),
    ],
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
