<?php

declare(strict_types=1);

namespace Proxies\__CG__\Tests\Unit\Util {
    class ProxiedEntity extends \Tests\Unit\Util\ProxiedEntity
    {
    }
}

namespace Tests\Unit\Util {
    use ChamberOrchestra\FileBundle\Util\RealClass;
    use PHPUnit\Framework\TestCase;

    class ProxiedEntity
    {
    }

    final class RealClassTest extends TestCase
    {
        public function testAPlainObjectIsItsOwnClass(): void
        {
            self::assertSame(ProxiedEntity::class, RealClass::of(new ProxiedEntity()));
        }

        public function testADoctrineProxyIsTheClassItStandsFor(): void
        {
            self::assertSame(ProxiedEntity::class, RealClass::of(new \Proxies\__CG__\Tests\Unit\Util\ProxiedEntity()));
        }
    }
}
