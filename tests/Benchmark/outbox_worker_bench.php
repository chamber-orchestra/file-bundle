<?php

declare(strict_types=1);

/*
 * Benchmark (not a PHPUnit test, no thresholds): inline vs worker-only outbox.
 * usage: php tests/Benchmark/outbox_worker_bench.php <inline|worker> <scenario: latency|memory|budget> [N=200] [delayMs=20] [budgetMs=10]
 *  latency: p50/p95 of em->flush() of a replace and of a delete with a storage removal latency of delayMs;
 *           worker mode also reports queue age (flush -> the worker starts the removal) and the time to
 *           invalidation (flush -> FileInvalidationEvent) when the worker runs after a 200 ms pause.
 *  budget:  timed drain of N committed replacements with delayed removals, then an unbounded drain without the delay.
 *  memory:  N rows written in one long-lived process (outer transaction open, em cleared each time) and then
 *           drained by repeated drainAll() calls of one process: memory after gc, per 1/4 of the rows.
 */

use ChamberOrchestra\FileBundle\Events\FileInvalidationEvent;
use ChamberOrchestra\FileBundle\Outbox\Outbox;
use ChamberOrchestra\FileBundle\Storage\StorageResolver;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Tests\Fixtures\Entity\UploadableOriginEntity;
use Tests\Integrational\TestKernel;
use Tests\Integrational\WorkerOnlyKernel;
use Tests\Support\FlakyStorage;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

[, $mode, $scenario] = $argv + [null, 'inline', 'latency'];
$n = (int) ($argv[3] ?? 200);
$delayMs = (int) ($argv[4] ?? 20);

$kernelClass = 'worker' === $mode && \class_exists(WorkerOnlyKernel::class) ? WorkerOnlyKernel::class : TestKernel::class;
$kernel = new $kernelClass('bench', false);
$kernel->boot();
$c = $kernel->getContainer()->get('test.service_container');
$em = $c->get('doctrine.orm.entity_manager');
$tool = new SchemaTool($em);
$tool->dropSchema($em->getMetadataFactory()->getAllMetadata());
$tool->createSchema($em->getMetadataFactory()->getAllMetadata());
$resolver = $c->get(StorageResolver::class);
$storage = new FlakyStorage($resolver->get('default'));
$resolver->add('default', $storage);
$outbox = $c->get(Outbox::class);
$conn = $em->getConnection();

$attach = static function (UploadableOriginEntity $e, string $content): void {
    $tmp = \tempnam(\sys_get_temp_dir(), 'up');
    \file_put_contents($tmp, $content);
    $e->setFile(new UploadedFile($tmp, 'f.txt', 'text/plain', null, true));
};
$pct = static function (array $v, float $p): float {
    \sort($v);

    return \round($v[(int) \min(\count($v) - 1, \floor($p * \count($v)))], 2);
};
$ms = static fn (float $from): float => (\microtime(true) - $from) * 1000;

if ('latency' === $scenario) {
    $storage->removeDelayUs = $delayMs * 1000;
    $flushedAt = [];
    $startedAt = [];
    $invalidatedAt = [];
    $storage->onRemove = static function (string $p) use (&$startedAt): void {
        $startedAt[\basename($p)] ??= \microtime(true);
    };
    $c->get('event_dispatcher')->addListener(FileInvalidationEvent::class, static function (FileInvalidationEvent $e) use (&$invalidatedAt): void {
        $invalidatedAt[\basename($e->relativePath)] = \microtime(true);
    });

    $replace = $delete = [];
    $entities = [];
    for ($i = 0; $i < $n; ++$i) {
        $e = new UploadableOriginEntity();
        $attach($e, 'v1-'.$i);
        $em->persist($e);
        $em->flush();
        $entities[] = $e;
    }
    $outbox->drainAll($conn); // nothing is due in inline mode; clears nothing else
    foreach ($entities as $e) {
        $old = \basename($e->getFilePath());
        $attach($e, 'v2');
        $t = \microtime(true);
        $em->flush(); // the "request": upload the new file, update the row, inline: remove the old one
        $replace[] = $ms($t);
        $flushedAt[$old] = \microtime(true);
    }
    foreach ($entities as $e) {
        $old = \basename($e->getFilePath());
        $t = \microtime(true);
        $em->remove($e);
        $em->flush();
        $delete[] = $ms($t);
        $flushedAt[$old] = \microtime(true);
    }
    $rows = (int) $conn->fetchOne('SELECT COUNT(*) FROM chamber_file_outbox');
    $out = ['mode' => $mode, 'N' => $n, 'delayMs' => $delayMs, 'rows_left_after_requests' => $rows, 'removes_during_requests' => $storage->removes,
        'replace_ms_p50' => $pct($replace, .5), 'replace_ms_p95' => $pct($replace, .95), 'delete_ms_p50' => $pct($delete, .5), 'delete_ms_p95' => $pct($delete, .95)];

    if ('worker' === $mode) {
        \usleep(200_000); // the worker is not instantaneous
        $t = \microtime(true);
        $done = $outbox->drainAll($conn);
        $age = $inval = [];
        foreach ($flushedAt as $name => $at) {
            if (isset($startedAt[$name], $invalidatedAt[$name])) {
                $age[] = ($startedAt[$name] - $at) * 1000;
                $inval[] = ($invalidatedAt[$name] - $at) * 1000;
            }
        }
        $out += ['worker_done' => $done, 'worker_total_ms' => \round($ms($t), 1), 'queue_age_ms_p50' => $pct($age, .5), 'queue_age_ms_p95' => $pct($age, .95),
            'time_to_invalidation_ms_p50' => $pct($inval, .5), 'time_to_invalidation_ms_p95' => $pct($inval, .95), 'rows_left' => (int) $conn->fetchOne('SELECT COUNT(*) FROM chamber_file_outbox')];
    }
    echo \json_encode($out, \JSON_PRETTY_PRINT), "\n";

    return;
}

// memory and budget: rows are written while an outer transaction stays open (a long-lived process that wraps work in one transaction)
$mem = static function (): float {
    \gc_collect_cycles();

    return \round(\memory_get_usage() / 1048576, 2);
};
$samples = ['start' => $mem()];
$conn->beginTransaction();
for ($i = 0; $i < $n; ++$i) {
    $e = new UploadableOriginEntity();
    $attach($e, 'a'.$i);
    $em->persist($e);
    $em->flush();
    $attach($e, 'b'.$i);
    $em->flush(); // replace: one outbox row, the entity is handed to the outbox
    $em->clear();
    unset($e);
    if (0 === ($i + 1) % \max(1, \intdiv($n, 4))) {
        $samples['after_'.($i + 1).'_enqueued'] = $mem();
    }
}
$conn->commit();
$rows = (int) $conn->fetchOne('SELECT COUNT(*) FROM chamber_file_outbox');
if ('budget' === $scenario) {
    $budgetMs = (float) ($argv[5] ?? 10);
    $storage->removeDelayUs = $delayMs * 1000;
    $started = \hrtime(true);
    $completed = $outbox->drainAll($conn, maxSeconds: $budgetMs / 1000);
    $elapsedMs = (\hrtime(true) - $started) / 1e6;
    $storage->removeDelayUs = 0;
    $remaining = $outbox->drainAll($conn);
    if ($rows !== $n || $completed + $remaining !== $rows) {
        throw new RuntimeException('The two drains did not account for all enqueued rows.');
    }
    echo \json_encode(\compact('mode', 'rows', 'budgetMs', 'delayMs', 'elapsedMs', 'completed', 'remaining'), \JSON_THROW_ON_ERROR), "\n";

    return;
}
$samples['after_commit'] = $mem();
$done = 0;
$loop = 0;
do { // the worker loop: one drainAll per iteration in the same process
    $d = $outbox->drainAll($conn, null, 100);
    $done += $d;
    if (0 === ++$loop % 10) {
        $samples['worker_loop_'.$loop] = $mem();
    }
} while ($d > 0);
$samples['after_worker'] = $mem();
echo \json_encode(['mode' => $mode, 'N' => $n, 'rows_enqueued' => $rows, 'processed' => $done, 'MiB_after_gc' => $samples, 'peak_MiB' => \round(\memory_get_peak_usage() / 1048576, 2)], \JSON_PRETTY_PRINT), "\n";
