<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\FileBundle\Util;

use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Detects files a browser or a web server would execute when they are published as they are:
 * HTML/SVG/JS (stored XSS on the site origin) and server-side scripts. Judged by every name part
 * (shell.php.jpg), the real name and the sniffed content type, not by the client-sent MIME alone.
 */
final class ActiveContent
{
    private const array EXTENSIONS = [
        'html', 'htm', 'xhtml', 'shtml', 'svg', 'svgz', 'xsl', 'xslt', 'js', 'mjs', 'swf',
        'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'pht', 'phps', 'phar',
        'cgi', 'pl', 'py', 'asp', 'aspx', 'jsp', 'htaccess',
    ];

    private const array MIME_TYPES = [
        'text/html', 'application/xhtml+xml', 'image/svg+xml', 'text/xsl',
        'text/javascript', 'application/javascript', 'application/x-javascript',
        'application/x-httpd-php', 'application/x-php', 'text/x-php',
    ];

    public static function isActive(File $file): bool
    {
        $names = [$file->getFilename()];
        if ($file instanceof UploadedFile) {
            $names[] = $file->getClientOriginalName();
        }

        foreach ($names as $name) {
            // every dot-separated part after the first: a server may pick the handler from any of them
            $parts = \explode('.', \strtolower(\basename($name)));
            \array_shift($parts);
            if ([] !== \array_intersect($parts, self::EXTENSIONS)) {
                return true;
            }
        }

        $extension = $file->guessExtension();
        if (null !== $extension && \in_array(\strtolower($extension), self::EXTENSIONS, true)) {
            return true;
        }

        $mime = $file->getMimeType();

        return null !== $mime && \in_array(\strtolower($mime), self::MIME_TYPES, true);
    }
}
