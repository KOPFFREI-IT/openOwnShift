<?php
/**
 * tools/build-dist.sh builds the update and the fresh-install package. Both
 * carry the handbooks in docs/ (blocked from the web like the other private
 * directories); only the fresh-install package has setup.php.
 */

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;

class BuildDistTest extends TestCase
{
    private string $package = '';

    protected function tearDown(): void
    {
        if ($this->package !== '') {
            exec('rm -rf ' . escapeshellarg($this->package) . ' ' . escapeshellarg($this->package . '-fresh-install'));
        }
        // Only removed when empty, packages built by hand stay
        @rmdir(BASE_PATH . '/05-dist');
    }

    public function testPackagesContainTheHandbooks(): void
    {
        $description = 'phpunit' . bin2hex(random_bytes(4));
        exec('bash ' . escapeshellarg(BASE_PATH . '/tools/build-dist.sh') . ' ' . escapeshellarg($description) . ' 2>&1', $output, $code);
        $packages = glob(BASE_PATH . "/05-dist/OwnShift-v*-$description");
        $this->package = $packages[0] ?? '';
        $this->assertSame(0, $code, implode("\n", $output));
        $this->assertNotSame('', $this->package);

        foreach ([$this->package, $this->package . '-fresh-install'] as $dir) {
            // The README stays in the repository: its links and screenshots point into it
            $this->assertFileDoesNotExist("$dir/docs/README.md");
            $this->assertFileEquals(BASE_PATH . '/BETREIBERHANDBUCH.md', "$dir/docs/BETREIBERHANDBUCH.md");
            $this->assertFileEquals(BASE_PATH . '/03-docs/HANDBUCH.md', "$dir/docs/HANDBUCH.md");
            $this->assertStringContainsString('Require all denied', (string)file_get_contents("$dir/docs/.htaccess"));
            $this->assertFileExists("$dir/LICENSE");
        }
        $this->assertFileDoesNotExist($this->package . '/public/setup.php');
        $this->assertFileExists($this->package . '-fresh-install/public/setup.php');
        // The root .htaccess blocks docs/ like the other private directories
        $this->assertMatchesRegularExpression('#RewriteRule \^\([a-z|]*\bdocs\b[a-z|]*\)/ - \[F,L\]#', (string)file_get_contents($this->package . '/.htaccess'));
    }
}
