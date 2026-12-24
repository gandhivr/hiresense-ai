<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Anything before `<?php` is sent to the browser with every response that loads the file.
 * Four stray spaces at the top of routes/api.php once broke every 204 answer
 * (Node's HTTP parser, used by Vite's proxy, rejects a 204 with a body) and crashed the proxy.
 */
class SourceFilesTest extends TestCase
{
    public function test_php_files_start_with_the_open_tag(): void
    {
        $root = dirname(__DIR__, 2);
        $offenders = [];

        foreach (['app', 'bootstrap', 'config', 'database', 'routes', 'public'] as $dir) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/{$dir}", RecursiveDirectoryIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if ($file->getExtension() !== 'php' || str_contains($file->getPathname(), 'bootstrap'.DIRECTORY_SEPARATOR.'cache')) {
                    continue;
                }
                $start = (string) file_get_contents($file->getPathname(), length: 5);
                if ($start !== '<?php') {
                    $offenders[] = substr($file->getPathname(), strlen($root) + 1);
                }
            }
        }

        $this->assertSame([], $offenders, 'These files send bytes before <?php: '.implode(', ', $offenders));
    }
}
