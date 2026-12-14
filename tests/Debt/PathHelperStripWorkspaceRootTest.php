<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Debt;

use PHPUnit\Framework\TestCase;
use Sebb\QualityNotes\Support\PathHelper;

final class PathHelperStripWorkspaceRootTest extends TestCase
{
    public function testStripsMatchingUnixAndWindowsRoots(): void
    {
        self::assertSame(
            'src/Service/Alpha.php',
            PathHelper::stripWorkspaceRoot('/tmp/repo/src/./Service/Alpha.php', ['/tmp/repo']),
        );

        self::assertSame(
            'src/Service/Alpha.php',
            PathHelper::stripWorkspaceRoot('C:\\repo\\src\\Service\\Alpha.php', ['C:\\repo']),
        );

        self::assertSame(
            'src/Service/Alpha.php',
            PathHelper::stripWorkspaceRoot('C:/repo/src/Service/Alpha.php', ['C:/repo/']),
        );
    }

    public function testReturnsDotWhenPathMatchesExactWorkspaceRootIncludingFilesystemAndDriveRoots(): void
    {
        self::assertSame('.', PathHelper::stripWorkspaceRoot('/tmp/repo', ['/tmp/repo']));
        self::assertSame('.', PathHelper::stripWorkspaceRoot('/tmp/repo/', ['/tmp/repo']));
        self::assertSame('.', PathHelper::stripWorkspaceRoot('C:\\repo', ['C:/repo']));
        self::assertSame('.', PathHelper::stripWorkspaceRoot('/', ['/']));
        self::assertSame('src/A.php', PathHelper::stripWorkspaceRoot('/src/A.php', ['/']));
        self::assertSame('src/A.php', PathHelper::stripWorkspaceRoot('src/A.php', ['/']));
        self::assertSame('.', PathHelper::stripWorkspaceRoot('C:/', ['C:/']));
        self::assertSame('.', PathHelper::stripWorkspaceRoot('C:\\', ['C:/']));
        self::assertSame('.', PathHelper::stripWorkspaceRoot('C:/', ['C:\\']));
        self::assertSame('.', PathHelper::stripWorkspaceRoot('C:\\', ['C:\\']));
        self::assertSame('src/A.php', PathHelper::stripWorkspaceRoot('C:\\src\\A.php', ['C:/']));
        self::assertSame('src/A.php', PathHelper::stripWorkspaceRoot('C:/src/A.php', ['C:\\']));
    }

    public function testResolvedFilesystemRootStillStripsRootPrefix(): void
    {
        $roots = PathHelper::resolveWorkspaceRoots('/');

        self::assertSame(['/'], $roots);
        self::assertSame('src/A.php', PathHelper::stripWorkspaceRoot('/src/A.php', $roots));
        self::assertSame('.', PathHelper::stripWorkspaceRoot('/', $roots));
    }

    public function testDoesNotStripPartialPrefixMatches(): void
    {
        self::assertSame(
            '/tmp/repo2/src/A.php',
            PathHelper::stripWorkspaceRoot('/tmp/repo2/src/A.php', ['/tmp/repo']),
        );

        self::assertSame(
            'C:/repo2/src/A.php',
            PathHelper::stripWorkspaceRoot('C:\\repo2\\src\\A.php', ['C:/repo']),
        );
    }

    public function testStripsUncWorkspaceRoots(): void
    {
        self::assertSame(
            'src/Service/Alpha.php',
            PathHelper::stripWorkspaceRoot('\\\\server\\share\\repo\\src\\Service\\Alpha.php', ['\\\\server\\share\\repo']),
        );

        self::assertSame(
            'src/Service/Alpha.php',
            PathHelper::stripWorkspaceRoot('//server/share/repo/src/Service/Alpha.php', ['\\\\server\\share\\repo']),
        );
    }

    public function testSupportsMultipleRootsAndFallsBackToNormalizedPath(): void
    {
        $roots = ['/var/folders/link/repo', '/private/var/folders/link/repo'];

        self::assertSame(
            'src/B.php',
            PathHelper::stripWorkspaceRoot('/private/var/folders/link/repo/src/B.php', $roots),
        );

        self::assertSame(
            'src/Foo.php',
            PathHelper::stripWorkspaceRoot('src\\./Foo.php', $roots),
        );

        self::assertSame(
            '/other/Foo.php',
            PathHelper::stripWorkspaceRoot('/other/tests/../Foo.php', $roots),
        );
    }
}
