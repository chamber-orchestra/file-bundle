<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\FileBundle\Storage;

/**
 * Optional capability of a storage: an identity of the stored object's content/instance. The outbox records it
 * before it copies or removes a file and refuses to remove an object whose identity changed since, i.e. a new
 * object that took over the name.
 */
interface VersionAwareStorageInterface
{
    /**
     * Opaque identity of the object stored at the resolved path; '' when nothing is stored there.
     */
    public function version(string $resolvedPath): string;
}
