#!/bin/bash
# All checks in order: static analysis (PHP and JS), PHPUnit, Playwright (E2E).
set -e
cd "$(dirname "$0")"

php vendor/bin/phpstan analyse --no-progress --memory-limit=256M
php vendor/bin/phpunit
npx eslint public 99-tests/E2E --max-warnings 0
npx knip
node 99-tests/js-importe.mjs
npx playwright test
