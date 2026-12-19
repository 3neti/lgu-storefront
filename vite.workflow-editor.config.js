import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/js/permit-workflow-editor.js', 'resources/js/permit-native-tour.js'],
            buildDirectory: 'workflow-editor',
        }),
    ],
});
