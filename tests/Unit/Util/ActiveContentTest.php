<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit\Util;

use ChamberOrchestra\FileBundle\Util\ActiveContent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class ActiveContentTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function cases(): iterable
    {
        yield 'html by name' => ['page.html', '<p>x</p>', true];
        yield 'svg by name' => ['logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>', true];
        yield 'php by name' => ['shell.php', 'x', true];
        yield 'double extension' => ['shell.php.jpg', 'x', true];
        yield 'uppercase' => ['PAGE.HTML', 'x', true];
        yield 'html disguised as txt' => ['notes.txt', '<!DOCTYPE html><html><body>x</body></html>', true];
        yield 'svg disguised as png' => ['pic.png', '<svg xmlns="http://www.w3.org/2000/svg"><script>1</script></svg>', true];
        yield 'plain text' => ['notes.txt', 'hello', false];
        yield 'pdf name' => ['doc.pdf', '%PDF-1.4', false];
    }

    #[DataProvider('cases')]
    public function testIsActive(string $clientName, string $content, bool $expected): void
    {
        $path = \tempnam(\sys_get_temp_dir(), 'active');
        \file_put_contents($path, $content);

        try {
            self::assertSame($expected, ActiveContent::isActive(new UploadedFile($path, $clientName, null, null, true)));
        } finally {
            @\unlink($path);
        }
    }
}
