<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\FileBundle\Exception;

/**
 * Another object holds the name now: the object an operation was recorded for is not there to be copied or removed.
 */
final class OwnershipLostException extends RuntimeException
{
}
