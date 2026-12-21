<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\FileBundle\DependencyInjection;

use Symfony\Component\Config\Definition\Builder\FloatNodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

final class Configuration implements ConfigurationInterface
{
    private const array SUPPORTED_STORAGE_DRIVERS = ['file_system', 's3'];
    private const array SUPPORTED_RETRY_MODES = ['legacy', 'standard', 'adaptive'];

    public function getConfigTreeBuilder(): TreeBuilder
    {
        $tb = new TreeBuilder('chamber_orchestra_file');

        $tb->getRootNode()
            ->children()
                ->scalarNode('default_storage')
                    ->resolvesAtCompileTime()
                    ->defaultNull()
                    ->info('Name of the default storage. If null, the first defined storage is used.')
                ->end()
                ->scalarNode('archive_path')
                    ->defaultValue('%kernel.project_dir%/var/archive')
                    ->info('Directory where files are moved when using Behaviour::Archive.')
                ->end()
                ->booleanNode('outbox_worker_only')
                    ->resolvesAtCompileTime()
                    ->defaultFalse()
                    ->info('Only store the outbox row at flush; the cleanup is done solely by chamber:file:outbox:process run by a worker/scheduler (no drain after flush, on kernel.terminate or console.terminate). PreRemoveEvent/PostRemoveEvent are not dispatched in this mode.')
                ->end()
                ->arrayNode('storages')
                    ->useAttributeAsKey('name')
                    ->requiresAtLeastOneElement()
                    ->arrayPrototype()
                        ->canBeEnabled()
                        ->children()
                            ->enumNode('driver')
                                ->resolvesAtCompileTime()
                                ->values(self::SUPPORTED_STORAGE_DRIVERS)
                                ->defaultValue('file_system')
                                ->beforeNormalization()
                                    // Scalar env placeholders are resolved after normalization. Never change their case.
                                    ->ifTrue(static fn (mixed $v): bool => \is_string($v) && \in_array(\strtolower($v), self::SUPPORTED_STORAGE_DRIVERS, true))
                                    ->then(static fn (string $v): string => \strtolower($v))
                                ->end()
                            ->end()
                            ->scalarNode('path')
                                ->defaultValue('%kernel.project_dir%/public/uploads')
                            ->end()
                            ->scalarNode('uri_prefix')
                                ->defaultNull()
                            ->end()
                            ->booleanNode('allow_active_content')
                                ->resolvesAtCompileTime()
                                ->defaultFalse()
                                ->info('Allow uploads that a browser or web server would execute (HTML, SVG, JS, PHP...). Enable only for storages that are not served from the site origin.')
                            ->end()
                            ->scalarNode('bucket')
                                ->defaultNull()
                            ->end()
                            ->scalarNode('region')
                                ->defaultNull()
                            ->end()
                            ->scalarNode('endpoint')
                                ->defaultNull()
                            ->end()
                            ->booleanNode('path_style')
                                ->resolvesAtCompileTime()
                                ->defaultFalse()
                                ->info('Use path-style addressing (required for LocalStack and some S3-compatible services).')
                            ->end()
                            ->arrayNode('credentials')
                                ->children()
                                    ->scalarNode('key')->isRequired()->end()
                                    ->scalarNode('secret')->isRequired()->end()
                                ->end()
                            ->end()
                            ->arrayNode('http')
                                ->info('S3 client HTTP timeouts. If set, both timeout keys are required. Ignored by the file_system driver.')
                                ->children()
                                    ->append(self::positiveSeconds('connect_timeout', 'Connection phase timeout, seconds.'))
                                    ->append(self::positiveSeconds('timeout', 'Whole transfer timeout including the connection, seconds.'))
                                    ->booleanNode('forbid_reuse')
                                        ->resolvesAtCompileTime()
                                        ->info('Never reuse a connection (CURLOPT_FORBID_REUSE, needs ext-curl). Independent of the timeouts. Default: true.')
                                    ->end()
                                ->end()
                            ->end()
                            ->arrayNode('retries')
                                ->info('S3 client retry policy. If set, both keys are required. Ignored by the file_system driver.')
                                ->children()
                                    ->enumNode('mode')
                                        ->values(self::SUPPORTED_RETRY_MODES)
                                        ->isRequired()
                                    ->end()
                                    ->integerNode('max_attempts')
                                        ->min(1)
                                        ->isRequired()
                                        ->info('Total attempts per operation, the first one included.')
                                    ->end()
                                ->end()
                            ->end()
                        ->end()
                        ->validate()
                            ->ifTrue(static fn (array $v): bool => 's3' === ($v['driver'] ?? 'file_system') && (null === $v['bucket'] || '' === $v['bucket']))
                            ->thenInvalid('The "bucket" option is required when driver is "s3".')
                        ->end()
                        ->validate()
                            ->ifTrue(static fn (array $v): bool => 's3' === ($v['driver'] ?? 'file_system') && (null === $v['region'] || '' === $v['region']))
                            ->thenInvalid('The "region" option is required when driver is "s3".')
                        ->end()
                    ->end()
                ->end()
            ->end()
        ;

        return $tb;
    }

    private static function positiveSeconds(string $name, string $info): FloatNodeDefinition
    {
        $node = new FloatNodeDefinition($name);
        $node
            ->info($info)
            ->isRequired()
            ->beforeNormalization()
                // FloatNode accepts an int but returns it unchanged; the S3 client contract wants a float.
                ->ifTrue(static fn (mixed $v): bool => \is_int($v))
                ->then(static fn (int $v): float => (float) $v)
            ->end()
            ->validate()
                // D-28: below 1 ms or infinite, Guzzle 7 silently drops the timeout and Guzzle 8 fails every request.
                ->ifTrue(static fn (float $v): bool => !(\is_finite($v) && $v >= 0.001))
                // not thenInvalid(): it formats with json_encode(), which cannot encode INF
                ->then(static fn (float $v): never => throw new \InvalidArgumentException(\sprintf('The value must be a finite number of seconds >= 0.001, got %s.', \var_export($v, true))))
            ->end()
        ;

        return $node;
    }
}
