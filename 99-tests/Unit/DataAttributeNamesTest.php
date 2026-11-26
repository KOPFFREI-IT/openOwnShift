<?php
/**
 * One name per data attribute in the frontend: actions are dispatched through
 * data-action, an employee id travels in data-employee-id. Guards against the
 * German or shortened variants that existed before (data-aktion, data-ma-id,
 * data-mitarbeiter) coming back next to the English ones.
 */

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class DataAttributeNamesTest extends TestCase
{
    private const FORBIDDEN = '/data-[a-z-]*aktion|data-ma-id|data-mitarbeiter\b|dataset\.([a-zA-Z]*Aktion|aktion|maId|mitarbeiter)\b/';

    public function testOnlyDataActionAndDataEmployeeId(): void
    {
        $found = [];
        foreach (['public', '99-tests/E2E', 'tools'] as $dir) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(BASE_PATH . '/' . $dir));
            foreach ($files as $file) {
                $path = substr($file->getPathname(), strlen(BASE_PATH) + 1);
                if (!in_array($file->getExtension(), ['js', 'mjs', 'html', 'php', 'css'], true) || str_starts_with($path, 'public/js/lib/')) {
                    continue;
                }
                foreach (file($file->getPathname()) ?: [] as $number => $line) {
                    if (preg_match(self::FORBIDDEN, $line)) {
                        $found[] = $path . ':' . ($number + 1) . ': ' . trim($line);
                    }
                }
            }
        }
        $this->assertSame([], $found, 'Use data-action and data-employee-id');
    }
}
