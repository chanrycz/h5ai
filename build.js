const {createHash} = require('node:crypto');
const fs = require('node:fs/promises');
const path = require('node:path');
const esbuild = require('esbuild');
const JSZip = require('jszip');
const less = require('less');
const pug = require('pug');
const pkg = require('./package.json');

const source = path.join(__dirname, 'src/_h5ai');
const output = path.join(__dirname, 'build');
const browserTargets = ['chrome91', 'edge91', 'firefox90', 'safari15'];

async function listFiles(directory) {
    const entries = await fs.readdir(directory, {recursive: true, withFileTypes: true});
    return entries.filter(entry => entry.isFile()).map(entry => path.join(entry.parentPath, entry.name)).sort();
}

async function copyFile(from, to) {
    await fs.mkdir(path.dirname(to), {recursive: true});
    await fs.copyFile(from, to);
}

async function bundle(entry, outfile, banner, unitTests = false) {
    await esbuild.build({
        entryPoints: [entry],
        outfile,
        format: 'iife',
        bundle: true,
        minify: !unitTests,
        target: browserTargets,
        define: {global: 'globalThis'},
        banner: {js: banner},
        legalComments: 'eof',
        ...(unitTests ? {alias: {jsdom: path.join(__dirname, 'test/util/browser-jsdom.js')}} : {})
    });
}

async function buildApp(destination, staging) {
    for (const file of await listFiles(source)) {
        if (!/\.(?:js|less|pug)$/.test(file)) {
            await copyFile(file, path.join(destination, path.relative(source, file)));
        }
    }
    for (const file of ['README.md', 'CHANGELOG.md']) {
        await copyFile(path.join(__dirname, file), path.join(destination, file));
    }

    const index = path.join(destination, 'public/index.php');
    await fs.writeFile(index, (await fs.readFile(index, 'utf8')).replace('{{VERSION}}', pkg.version));

    const script = path.join(destination, 'public/js/scripts.js');
    const prelude = await fs.readFile(path.join(source, 'public/js/pre.js'), 'utf8');
    await bundle(path.join(source, 'public/js/scripts.js'), script, prelude);

    const styles = path.join(source, 'public/css/styles.less');
    const style = path.join(destination, 'public/css/styles.css');
    const stylesheet = await fs.readFile(styles, 'utf8');
    const includes = await listFiles(path.join(path.dirname(styles), 'lib'));
    const lessSource = stylesheet.replace('// @include "lib/*/*.less"', includes
        .map(file => path.relative(path.dirname(styles), file).split(path.sep).join('/'))
        .filter(file => /^lib\/[^/]+\/[^/]+\.less$/.test(file))
        .map(file => '@import "' + file + '";')
        .join('\n'))
        .replace(/^\/\/ @include "([^"]+)"$/gm, (_, file) => '@import ' + (file.endsWith('.css') ? '(inline) ' : '') + '"' + file + '";');
    const {css} = await less.render(lessSource, {filename: styles, math: 'always'});
    const {code} = await esbuild.transform(css, {loader: 'css', minify: true, target: browserTargets});
    await fs.mkdir(path.dirname(style), {recursive: true});
    await fs.writeFile(style, code);

    const digest = createHash('sha256').update(await fs.readFile(script)).update(code).digest('hex').slice(0, 16);
    const pages = path.join(source, 'private/php/pages');
    const builtPages = path.join(destination, 'private/php/pages');
    await fs.mkdir(builtPages, {recursive: true});
    for (const name of await fs.readdir(pages)) {
        if (name.endsWith('.php.pug')) {
            const html = pug.renderFile(path.join(pages, name), {pkg, digest});
            await fs.writeFile(path.join(builtPages, name.slice(0, -4)), html + '\n');
        }
    }

    const browserTests = path.join(staging, 'test');
    await copyFile(path.join(__dirname, 'test/index.html'), path.join(browserTests, 'index.html'));
    await copyFile(style, path.join(browserTests, 'h5ai-styles.css'));
    await bundle(path.join(__dirname, 'test/index.js'), path.join(browserTests, 'index.js'), prelude, true);
}

async function build() {
    await fs.mkdir(output, {recursive: true});
    if (await fs.realpath(output) !== output) {
        throw new Error('The build directory must be inside this checkout');
    }
    const staging = await fs.mkdtemp(path.join(output, '.h5ai-'));
    try {
        const destination = path.join(staging, '_h5ai');
        await buildApp(destination, staging);
        const zip = new JSZip();
        for (const file of await listFiles(destination)) {
            const name = path.relative(staging, file).split(path.sep).join('/');
            zip.file(name, await fs.readFile(file), {date: new Date('2000-01-01T00:00:00Z')});
        }
        const name = 'h5ai-' + pkg.version + '.zip';
        await fs.writeFile(path.join(staging, name), await zip.generateAsync({type: 'nodebuffer', compression: 'DEFLATE'}));
        for (const entry of ['_h5ai', 'test', name]) {
            const target = path.join(output, entry);
            const existing = await fs.realpath(target).catch(error => {
                if (error.code !== 'ENOENT') {
                    throw error;
                }
                return null;
            });
            if (existing !== null && existing !== target) {
                throw new Error('Build output resolves outside its expected path: ' + entry);
            }
            await fs.rm(target, {recursive: true, force: true});
            await fs.rename(path.join(staging, entry), target);
        }
        console.log(path.join(output, name));
    } finally {
        await fs.rm(staging, {recursive: true, force: true});
    }
}

build().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
