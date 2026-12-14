<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Support;

use PHPUnit\Framework\TestCase;
use Sebb\QualityNotes\Support\PathHelper;

final class PathHelperTest extends TestCase
{
    public function testIsAbsolute(): void
    {
        self::assertTrue(PathHelper::isAbsolute('/var/www/app'));
        self::assertTrue(PathHelper::isAbsolute('C:\\repo\\src'));
        self::assertTrue(PathHelper::isAbsolute('D:/repo/src'));
        self::assertTrue(PathHelper::isAbsolute('\\\\server\\share\\src'));
        self::assertTrue(PathHelper::isAbsolute('//server/share/src'));
        self::assertFalse(PathHelper::isAbsolute('src/Foo.php'));
        self::assertFalse(PathHelper::isAbsolute('./src/Foo.php'));
        self::assertFalse(PathHelper::isAbsolute('\\App\\Foo'));
    }

    public function testNormalizePath(): void
    {
        self::assertSame('src/Foo.php', PathHelper::normalizePath('src\\./Foo.php'));
        self::assertSame('src/Foo.php', PathHelper::normalizePath('tests/../src/Foo.php'));
        self::assertSame('../outside/Foo.php', PathHelper::normalizePath('../outside/Foo.php'));
        self::assertSame('/repo/src/Foo.php', PathHelper::normalizePath('/repo/tests/../src/./Foo.php'));
        self::assertSame('/Foo.php', PathHelper::normalizePath('/../../Foo.php'));
        self::assertSame('C:/repo/src/Foo.php', PathHelper::normalizePath('C:\\repo\\tests\\..\\src\\Foo.php'));
        self::assertSame('.', PathHelper::normalizePath('./'));
        self::assertSame('.', PathHelper::normalizePath('a/..'));
    }

    public function testResolveWorkspaceRootsPreservesFilesystemRootAndBuildsSingleSlashPrefixes(): void
    {
        self::assertSame(['/'], PathHelper::resolveWorkspaceRoots('/'));
        self::assertSame(['/'], PathHelper::resolveWorkspaceRootPrefixes('/'));
        self::assertSame(['/app/'], PathHelper::resolveWorkspaceRootPrefixes('/app'));
        self::assertSame(['/app/'], PathHelper::resolveWorkspaceRootPrefixes('/app/'));
        self::assertSame(['C:/repo/'], PathHelper::resolveWorkspaceRootPrefixes('C:\\repo\\'));
        self::assertSame(['/nonexistent-root/'], PathHelper::resolveWorkspaceRootPrefixes('/nonexistent-root'));
        self::assertSame([], PathHelper::resolveWorkspaceRootPrefixes(null));
        self::assertSame([], PathHelper::resolveWorkspaceRootPrefixes(''));
        self::assertSame([], PathHelper::resolveWorkspaceRootPrefixes('   '));

        foreach (PathHelper::resolveWorkspaceRootPrefixes('/') as $prefix) {
            self::assertStringEndsWith('/', $prefix);
            self::assertStringEndsNotWith('//', $prefix);
        }
    }

    public function testResolveWorkspaceRootsResolvesRelativeWorkspaceThroughRealpath(): void
    {
        $tempDir = sys_get_temp_dir() . '/pathhelper-relative-' . bin2hex(random_bytes(4));
        mkdir($tempDir . '/src', 0777, true);
        $originalCwd = getcwd();

        try {
            chdir($tempDir);
            $realDir = str_replace('\\', '/', realpath($tempDir) ?: $tempDir);
            $roots = PathHelper::resolveWorkspaceRoots('.');
            $prefixes = PathHelper::resolveWorkspaceRootPrefixes('src/..');

            self::assertContains($realDir, $roots);
            self::assertContains($realDir . '/', $prefixes);
            foreach ($prefixes as $prefix) {
                self::assertStringEndsWith('/', $prefix);
                self::assertStringEndsNotWith('//', $prefix);
            }
        } finally {
            if ($originalCwd !== false) {
                chdir($originalCwd);
            }
            @rmdir($tempDir . '/src');
            @rmdir($tempDir);
        }
    }
}
