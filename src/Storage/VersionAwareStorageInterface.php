<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\FileBundle\Storage;

use ChamberOrchestra\FileBundle\Exception\OwnershipLostException;

/**
 * Optional capability of a storage: an identity of the stored object's content/instance. The outbox records it
 * when the row is written and passes it to the copy and the removal, which the storage performs only on the object
 * that still has this identity (a conditional operation, not a check followed by an unconditional one), so a new
 * object that took over the name is never copied or removed.
 */
interface VersionAwareStorageInterface
{
    /**
     * Opaque identity of the object stored at the resolved path; '' when nothing is stored there.
     */
    public function version(string $resolvedPath): string;

    /**
     * Removes the object only if it still has $version. True: removed; false: nothing is stored there.
     *
     * @throws OwnershipLostException another object holds the name (it is left untouched)
     */
    public function removeIfVersion(string $resolvedPath, string $version): bool;

    /**
     * Like StorageInterface::download() for the object that has $version; leaves no target otherwise.
     *
     * @throws OwnershipLostException another object (or none) holds the name
     */
    public function downloadIfVersion(string $relativePath, string $targetPath, string $version): void;
}
