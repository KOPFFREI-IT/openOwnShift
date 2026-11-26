import js from "@eslint/js";

export default [
    {
        files: ["public/**/*.js"],
        ignores: ["public/js/lib/**", "public/css/**"],
        languageOptions: {
            ecmaVersion: 2022,
            sourceType: "module",
            globals: {
                // Browser globals
                window: "readonly",
                document: "readonly",
                console: "readonly",
                localStorage: "readonly",
                sessionStorage: "readonly",
                navigator: "readonly",
                location: "readonly",
                history: "readonly",
                fetch: "readonly",
                URL: "readonly",
                URLSearchParams: "readonly",
                FormData: "readonly",
                FileReader: "readonly",
                Blob: "readonly",
                setTimeout: "readonly",
                clearTimeout: "readonly",
                setInterval: "readonly",
                clearInterval: "readonly",
                requestAnimationFrame: "readonly",
                cancelAnimationFrame: "readonly",
                Event: "readonly",
                CustomEvent: "readonly",
                HTMLElement: "readonly",
                Node: "readonly",
                NodeList: "readonly",
                DOMParser: "readonly",
                MutationObserver: "readonly",
                ResizeObserver: "readonly",
                IntersectionObserver: "readonly",
                AbortController: "readonly",
                Headers: "readonly",
                Request: "readonly",
                Response: "readonly",
                performance: "readonly",
                crypto: "readonly",
                atob: "readonly",
                btoa: "readonly",
                structuredClone: "readonly",
                queueMicrotask: "readonly",
                // Loaded by a script tag
                flatpickr: "readonly",
                auth: "readonly", // auth.js
            }
        },
        rules: {
            "no-undef": "error",
            // app.js is loaded with ?v=; an import without that suffix would be a
            // second module and the app would run twice (every form sends twice)
            "no-restricted-imports": ["error", { "patterns": ["**/app.js"] }],
            // Messages and questions through ui/dialogs.js (showAlert, showConfirm, showPrompt)
            "no-restricted-globals": ["error", "alert", "confirm", "prompt"],
            // Secure-context APIs are missing on plain HTTP (an installation before
            // the certificate is set up): use generateId() and copyToClipboard()
            // from core/utils.js, which work without HTTPS
            "no-restricted-properties": ["error",
                { "object": "crypto", "property": "randomUUID", "message": "Use generateId() from core/utils.js (works without HTTPS)." },
                { "object": "crypto", "property": "subtle", "message": "crypto.subtle needs HTTPS; hash or encrypt on the server." },
                { "object": "navigator", "property": "clipboard", "message": "Use copyToClipboard() from core/utils.js (falls back without HTTPS)." },
            ],
            "no-unused-vars": ["warn", { 
                "argsIgnorePattern": "^_",
                "varsIgnorePattern": "^_",
                "caughtErrorsIgnorePattern": "^_"
            }],
        }
    },
    {
        // Playwright specs (Node, CommonJS); callbacks run in the browser
        // (page.evaluate) may use document/window/sessionStorage
        files: ["99-tests/E2E/**/*.js"],
        ignores: ["99-tests/E2E/report/**"],
        languageOptions: {
            ecmaVersion: 2022,
            sourceType: "commonjs",
            globals: {
                require: "readonly", module: "writable", process: "readonly", __dirname: "readonly",
                console: "readonly", fetch: "readonly", Buffer: "readonly", URL: "readonly",
                URLSearchParams: "readonly", setTimeout: "readonly",
                document: "readonly", window: "readonly", sessionStorage: "readonly", localStorage: "readonly",
            },
        },
        rules: {
            "no-undef": "error",
            "no-unused-vars": ["warn", { "argsIgnorePattern": "^_", "caughtErrorsIgnorePattern": "^_" }],
        },
    },
];
