# Tools

| File | Purpose |
|---|---|
| `build-dist.sh` | Builds the update package and the fresh-install package in `05-dist/` (see the README in the main directory). |
| `setup.php` | First-install wizard; the fresh-install package copies it into `public/`, where it deletes itself after the first admin is created. |
| `screenshots.mjs` | Regenerates `docs/screenshots/` with Playwright from the E2E test data (starts its own test server on port 3891). Run `node tools/screenshots.mjs`. |
| `style-snapshot.mjs` | Compares the computed styles of all pages before and after a CSS refactoring. |
| `demo-daten-supermarkt.js` | Fills an empty demo instance with sample data through the API (areas, employees, shifts, leave). Run it in the browser console as an admin; instructions are in the file header. Do not use it on systems with real data. |

The tools are not part of the deployment package (except `setup.php` in the fresh-install package).
