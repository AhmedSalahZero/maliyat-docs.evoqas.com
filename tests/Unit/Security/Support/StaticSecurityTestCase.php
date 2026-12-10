<?php

namespace Tests\Unit\Security\Support;

// ══════════════════════════════════════════════════════════════════
//  StaticSecurityTestCase  (security test support)
//
//  Base class for security checks that only READ the source code.
//  Ported from the FinVero NBFS security suite.
//
//  These tests deliberately extend plain PHPUnit, not Laravel's
//  TestCase: they need no database and no booted application, so they
//  run in a fraction of a second and can never be skipped because a
//  database was unreachable — a silent skip is the enemy of a security
//  check.
//
//  @layer    Test support
// ══════════════════════════════════════════════════════════════════

use PHPUnit\Framework\TestCase;

abstract class StaticSecurityTestCase extends TestCase
{
    protected string $root;

    protected SourceScanner $scan;

    protected function setUp(): void
    {
        parent::setUp();

        // tests/Unit/Security/Support/<this file>  ->  project root is four levels up.
        $this->root = dirname(__DIR__, 4);
        $this->scan = new SourceScanner($this->root);
    }

    /** Contents of a project file, or fail loudly if it has moved. */
    protected function read(string $relativePath): string
    {
        $path = $this->root.'/'.$relativePath;

        $this->assertFileExists(
            $path,
            "Security test expected {$relativePath} to exist. If the file was moved or renamed, update this test so the check keeps protecting it."
        );

        return (string) file_get_contents($path);
    }

    /** @return list<string> every file with this extension under a project folder (or the single file itself) */
    protected function files(string $relative, string $extension = 'php'): array
    {
        $path = $this->root.'/'.$relative;

        if (is_file($path)) {
            return [$path];
        }

        if (! is_dir($path)) {
            return [];
        }

        $found = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->isFile() && $file->getExtension() === $extension) {
                $found[] = str_replace('\\', '/', $file->getPathname());
            }
        }
        sort($found);

        return $found;
    }

    protected function relative(string $path): string
    {
        return ltrim(str_replace(str_replace('\\', '/', $this->root), '', str_replace('\\', '/', $path)), '/');
    }
}
