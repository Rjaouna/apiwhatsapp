import { mkdir, copyFile } from 'node:fs/promises';

const files = {
    'bootstrap/dist/css/bootstrap.min.css': 'bootstrap/bootstrap.min.css',
    'bootstrap/dist/js/bootstrap.bundle.min.js': 'bootstrap/bootstrap.bundle.min.js',
    'bootstrap-icons/font/bootstrap-icons.min.css': 'icons/bootstrap-icons.min.css',
    'bootstrap-icons/font/fonts/bootstrap-icons.woff2': 'icons/fonts/bootstrap-icons.woff2',
    'bootstrap-icons/font/fonts/bootstrap-icons.woff': 'icons/fonts/bootstrap-icons.woff',
    '@fontsource-variable/inter/files/inter-latin-wght-normal.woff2': 'fonts/inter.woff2',
    '@hotwired/stimulus/dist/stimulus.js': 'stimulus.js',
    'chart.js/dist/chart.umd.js': 'chart.js',
};

for (const [source, target] of Object.entries(files)) {
    const destination = new URL('../assets/vendor/' + target, import.meta.url);
    await mkdir(new URL('.', destination), { recursive: true });
    await copyFile(new URL('../node_modules/' + source, import.meta.url), destination);
}

