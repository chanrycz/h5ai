const globals = require('globals');

module.exports = [
    {ignores: ['build/**', 'local/**', 'coverage/**']},
    {
        files: ['**/*.js'],
        languageOptions: {
            sourceType: 'commonjs',
            globals: globals.node
        },
        linterOptions: {reportUnusedDisableDirectives: 'off'},
        rules: {
            'for-direction': 'error',
            'no-async-promise-executor': 'error',
            'no-constant-binary-expression': 'error',
            'no-dupe-args': 'error',
            'no-dupe-keys': 'error',
            'no-invalid-regexp': 'error',
            'no-undef': 'error',
            'no-unreachable': 'error',
            'no-unsafe-finally': 'error',
            'use-isnan': 'error',
            'valid-typeof': 'error'
        }
    },
    {
        files: ['src/_h5ai/public/js/**/*.js', 'test/**/*.js'],
        languageOptions: {globals: globals.browser}
    }
];
