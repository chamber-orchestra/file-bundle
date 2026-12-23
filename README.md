# ChamberOrchestra File Bundle

[![PHP Composer](https://github.com/chamber-orchestra/file-bundle/actions/workflows/php.yml/badge.svg)](https://github.com/chamber-orchestra/file-bundle/actions/workflows/php.yml)
[![PHPStan](https://img.shields.io/badge/PHPStan-max-brightgreen.svg)](https://phpstan.org/)
[![PHP-CS-Fixer](https://img.shields.io/badge/code%20style-PER--CS%20%2F%20Symfony-blue.svg)](https://cs.symfony.com/)
[![Latest Stable Version](https://img.shields.io/packagist/v/chamber-orchestra/file-bundle.svg)](https://packagist.org/packages/chamber-orchestra/file-bundle)
[![Total Downloads](https://img.shields.io/packagist/dt/chamber-orchestra/file-bundle.svg)](https://packagist.org/packages/chamber-orchestra/file-bundle)
[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](LICENSE)
[![PHP 8.5+](https://img.shields.io/badge/PHP-8.5%2B-777BB4.svg)](https://www.php.net/)
[![Symfony 8.2](https://img.shields.io/badge/Symfony-8.2-000000.svg)](https://symfony.com/)

A Symfony bundle for automatic file upload and image upload handling on Doctrine ORM entities. Mark your entity with PHP attributes, and the bundle transparently uploads, injects, and removes files through Doctrine lifecycle events.

Supports local filesystem and Amazon S3 storage backends, multiple named storages, CDN integration, pluggable naming strategies, file archiving, and Doctrine embeddables.

### Features

- **Automatic file uploads** via Doctrine lifecycle events — no manual upload logic
- **Multiple storage backends** — local filesystem, Amazon S3, MinIO
- **Per-entity storage** — different entities can use different storages
- **CDN support** — serve files through CloudFront, Cloudflare, or any CDN
- **Private/secure storage** — store files outside the web root with controlled access
- **File archiving** — archive files before deletion instead of permanent removal
- **Image support** — dimensions, EXIF metadata, orientation detection
- **Doctrine embeddables** — uploadable fields inside embedded objects
- **Pluggable naming strategies** — hashing (default), original name, or custom
- **Symfony Form integration** — compound FileType with delete checkbox and file preservation
- **Symfony Serializer integration** — normalizes files to absolute URLs

## 8.2.8 — Cleanup and archive writes

PostgreSQL cleanup workers claim outbox entries with RETURNING and check the deadline before each claim. Archive writes use bounded buffers and reject a source whose file identity changed before writing.

[Changes since v8.2.7](https://github.com/chamber-orchestra/file-bundle/compare/v8.2.7...v8.2.8)

## Requirements

- PHP 8.5+
- Symfony 8.2
- Doctrine ORM

## Installation

```bash
composer require chamber-orchestra/file-bundle
```

For S3 storage support:

```bash
composer require aws/aws-sdk-php
```

## Quick Start

### 1. Configure the bundle

```yaml
# config/packages/chamber_orchestra_file.yaml
chamber_orchestra_file:
    storages:
        default:
            driver: file_system
            path: '%kernel.project_dir%/public/uploads'
            uri_prefix: '/uploads'
```

### 2. Add attributes to your entity

```php
use ChamberOrchestra\FileBundle\Mapping\Attribute\Uploadable;
use ChamberOrchestra\FileBundle\Mapping\Attribute\UploadableProperty;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\HttpFoundation\File\File;

#[ORM\Entity]
#[Uploadable]
class Composition
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    private string $title;

    #[UploadableProperty(mappedBy: 'scorePath')]
    private ?File $score = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $scorePath = null;

    // getters and setters...

    public function getScore(): ?File
    {
        return $this->score;
    }

    public function setScore(?File $score): void
    {
        $this->score = $score;
    }
}
```

### 3. Upload a file

```php
use Symfony\Component\HttpFoundation\File\UploadedFile;

$composition = new Composition();
$composition->setTitle('Symphony No. 5');
$composition->setScore($uploadedFile);

$entityManager->persist($composition);
$entityManager->flush();
```

That's it. The bundle handles the rest:
- Moves the file to the configured storage path
- Persists the relative path in `scorePath`
- On subsequent loads, injects a `Model\File` object with the resolved path and URI

### 4. Access the file

After loading the entity from the database, the `score` property holds a `ChamberOrchestra\FileBundle\Model\File` instance:

```php
$composition = $entityManager->find(Composition::class, 1);

$file = $composition->getScore();
$file->getUri();      // "/uploads/symphony_no_5_a1b2c3.pdf"
$file->getPathname(); // "/var/www/public/uploads/symphony_no_5_a1b2c3.pdf"
```

## Configuration

The bundle supports multiple named storages. Each storage is defined under the `storages` key and can use different drivers and settings.

### Local Filesystem

```yaml
chamber_orchestra_file:
    storages:
        default:
            driver: file_system
            path: '%kernel.project_dir%/public/uploads'
            uri_prefix: '/uploads'
```

### Amazon S3

```yaml
chamber_orchestra_file:
    storages:
        default:
            driver: s3
            bucket: my-recordings-bucket
            region: us-east-1
            uri_prefix: '/uploads'        # optional, uses S3 URLs if omitted
            endpoint: 'http://localhost:9000' # optional, for MinIO/localstack
```

`download()` writes the object body straight to the target path. If it fails (a timeout or a dropped connection
mid-body, for example), the target file may hold a partial body, or the body of the S3 error answer (XML) that the
SDK wrote there. The bundle does not delete it, also not in the
archive path (`Behaviour::Archive`): the caller deletes it.

#### S3 timeouts and retries

Two optional blocks set the HTTP timeouts and the retry policy of the storage's `S3Client`:

```yaml
chamber_orchestra_file:
    storages:
        default:
            driver: s3
            bucket: my-recordings-bucket
            region: eu-west-2
            credentials:
                key: '%env(S3_KEY)%'
                secret: '%env(S3_SECRET)%'
            http:
                connect_timeout: 5   # seconds, finite, >= 0.001: the connection phase only
                timeout: 10          # seconds, finite, >= 0.001: the whole transfer, connection included
            retries:
                mode: standard       # legacy, standard or adaptive
                max_attempts: 2      # >= 1, the first attempt included
```

- If a block is set, every key of that block is required. A missing, unknown or invalid key (a timeout that is
  infinite (`.inf`) or below `0.001`, a non-number, a mode outside the list, a non-integer or < 1 `max_attempts`)
  fails configuration processing with an `InvalidConfigurationException` that names the key path, e.g.
  `chamber_orchestra_file.storages.default.http`.
- The timeouts must be finite and at least `0.001` because Guzzle cannot use other values: Guzzle 7 silently disables
  such a timeout, and Guzzle 8 rejects every request. To have no timeout, leave `http` unset.
- Write the values as literals. An environment placeholder (`%env(float:…)%`, `%env(int:…)%`) fails this validation:
  Symfony validates a placeholder with a dummy value (0 for `float` and `int`), which is below `0.001` (or below 1
  for `max_attempts`).
- A block that is not set is not passed to the client: without both blocks the `S3Client` arguments are exactly those
  of 8.1.4, and the SDK defaults apply.
- The `file_system` driver accepts and ignores both blocks, so an environment can override an `s3` storage with
  `driver: file_system` without removing them.
- The timeouts are enforced by Guzzle's curl handler (`ext-curl`). They do not bound:
  - credential resolution when `credentials` is not set: the SDK then walks its provider chain (env, ini, ECS, IMDS)
    outside these timeouts and retries, so a bounded operation time needs static `credentials`;
  - requests made through the PHP stream handler (no `ext-curl`, or the `stream` request option); with `http` set,
    a missing `ext-curl` fails the container compilation, and on Guzzle 8+ the `stream` request option fails the
    request (see the `CURLOPT_FORBID_REUSE` item below);
  - DNS resolution, unless libcurl uses an asynchronous resolver.
- With `http` set, the client does not follow redirects (`allow_redirects: false`), and a step in the `init` step of
  the client's handler list turns a 3xx answer into an error that is not retried (one HTTP request):
  - `301` → `Aws\S3\Exception\PermanentRedirectException` (the SDK's own handling);
  - any other 3xx (`302`, `307`, …, with or without `Location`) → exactly `Aws\S3\Exception\S3Exception` without an
    AWS error code (`getAwsErrorCode()` is `null`, so it never reads as `NoSuchKey`) and with `isConnectionError()`
    false. It carries no HTTP response, so `getResponse()` and `getStatusCode()` are `null`; the status is in the
    message and in `getResult()['@metadata']['statusCode']`.

  `upload()` and `download()` wrap both in the bundle's `RuntimeException`. `remove()` rethrows them unchanged: it
  returns `false` only for `NoSuchKey`, so a 3xx never reads as a missing object. An endpoint that redirects (for
  example a `307` to another host) therefore fails every operation of a storage with `http`: check that the endpoint
  answers without redirects before you set `http`. A storage without `http` follows redirects as in 8.1.4.
- With `http` set, the client never reuses a connection by default (`curl: [CURLOPT_FORBID_REUSE => true]` in the
  client's `http` argument; set `http.forbid_reuse: false` to keep connections alive, which also drops the
  `ext-curl` requirement of this item): every request opens a new TCP (and TLS) connection. Guzzle therefore never re-sends a request on
  a dead reused connection, and one SDK attempt is one HTTP request. A storage without `http` reuses connections as
  in 8.1.4.
  - A storage with `http` requires `ext-curl`: without it, compiling the container fails with the `Error`
    `Undefined constant "CURLOPT_FORBID_REUSE"`.
  - On Guzzle 8+, requests to the client of such a storage with the `stream` request option fail: Guzzle's
    `StreamHandler` rejects a request with the `curl` option (`InvalidArgumentException`).

### Multiple Storages

Define as many storages as you need. Each entity can select which storage to use via the `#[Uploadable]` attribute:

```yaml
chamber_orchestra_file:
    default_storage: public          # optional, first enabled storage is used if omitted
    storages:
        public:
            driver: file_system
            path: '%kernel.project_dir%/public/uploads'
            uri_prefix: '/uploads'
        secure:
            driver: file_system
            path: '%kernel.project_dir%/var/share'
        archive:
            driver: s3
            bucket: orchestra-archive
            region: eu-west-1
```

When only one storage is defined, it becomes the default automatically.

### Secure Storage (private files)

For files that should not be publicly accessible (contracts, invoices, internal documents), define a storage without a `uri_prefix`:

```yaml
chamber_orchestra_file:
    storages:
        default:
            driver: file_system
            path: '%kernel.project_dir%/public/uploads'
            uri_prefix: '/uploads'
        secure:
            driver: file_system
            path: '%kernel.project_dir%/var/share'
```

Files stored via a storage with no URI prefix have `getUri()` returning `null`. To serve them, use a controller that reads the file and streams the response with appropriate access control:

```php
#[Uploadable(storage: 'secure', prefix: 'contracts')]
class Contract
{
    #[UploadableProperty(mappedBy: 'documentPath')]
    private ?File $document = null;

    #[ORM\Column(nullable: true)]
    private ?string $documentPath = null;
}
```

### Disabling a Storage

A storage can be temporarily disabled without removing its configuration:

```yaml
chamber_orchestra_file:
    storages:
        default:
            driver: file_system
            path: '%kernel.project_dir%/public/uploads'
            uri_prefix: '/uploads'
        staging:
            enabled: false
            driver: s3
            bucket: staging-uploads
            region: us-east-1
```

### Configuration Reference

| Option | Type | Default | Description |
|---|---|---|---|
| `default_storage` | `string\|null` | `null` | Name of the default storage. If null, the first enabled storage is used |
| `storages` | `map` | required | Named storage definitions (at least one required) |
| `storages.*.enabled` | `bool` | `true` | Whether this storage is active |
| `storages.*.driver` | `string` | `file_system` | Storage driver: `file_system` or `s3` |
| `storages.*.path` | `string` | `%kernel.project_dir%/public/uploads` | Filesystem path (file_system driver) |
| `storages.*.uri_prefix` | `string\|null` | `null` | Public URI prefix. Null means files are not web-accessible |
| `storages.*.bucket` | `string\|null` | `null` | S3 bucket name (required for s3 driver) |
| `storages.*.region` | `string\|null` | `null` | AWS region (required for s3 driver) |
| `storages.*.endpoint` | `string\|null` | `null` | Custom S3 endpoint for MinIO/localstack |
| `storages.*.path_style` | `bool` | `false` | Path-style addressing (LocalStack and some S3-compatible services) |
| `storages.*.credentials.key` | `string` | — | S3 access key; required when `credentials` is set. Without `credentials` the SDK provider chain is used |
| `storages.*.credentials.secret` | `string` | — | S3 secret key; required when `credentials` is set |
| `storages.*.http.connect_timeout` | `float` | — | Connection phase timeout, seconds, finite, >= 0.001; required when `http` is set (s3 driver only) |
| `storages.*.http.timeout` | `float` | — | Whole transfer timeout including the connection, seconds, finite, >= 0.001; required when `http` is set (s3 driver only) |
| `storages.*.http.forbid_reuse` | `bool` | `true` | Never reuse a connection (`CURLOPT_FORBID_REUSE`, needs `ext-curl`); independent of the timeouts; `false` keeps connections alive (s3 driver only) |
| `storages.*.allow_active_content` | `bool` | `false` | Permit uploads of HTML, SVG, JS and server scripts into this storage. Enable only for storages not served from the site origin |
| `storages.*.retries.mode` | `string` | — | SDK retry mode: `legacy`, `standard` or `adaptive`; required when `retries` is set (s3 driver only) |
| `storages.*.retries.max_attempts` | `int` | — | Total attempts, the first one included, >= 1; required when `retries` is set (s3 driver only) |
| `archive_path` | `string` | `%kernel.project_dir%/var/archive` | Local directory for archived files (`Behaviour::Archive`) |

Symfony 8.2 resolves `default_storage`, `outbox_worker_only` and the storage options `enabled`, `driver`,
`allow_active_content`, `path_style` and `http.forbid_reuse` when compiling the container. Use
`'%env(bool:ALLOW_ACTIVE_CONTENT)%'` for a boolean and lowercase `file_system` or `s3` for an environment-supplied
driver. Set these values before warming the cache and rebuild the container when they change. Storage credentials
can still use runtime environment variables.

## Entity Attributes

### `#[Uploadable]`

Applied to the entity class. Options:

| Option | Type | Default | Description |
|---|---|---|---|
| `prefix` | `string` | `''` | Subdirectory within the storage path |
| `namingStrategy` | `string` | `HashingNamingStrategy::class` | Class implementing `NamingStrategyInterface` |
| `behaviour` | `Behaviour` | `Behaviour::Remove` | What happens to files on entity update/delete |
| `storage` | `string` | `'default'` | Named storage backend to use |

```php
use ChamberOrchestra\FileBundle\Mapping\Attribute\Uploadable;
use ChamberOrchestra\FileBundle\Mapping\Helper\Behaviour;
use ChamberOrchestra\FileBundle\NamingStrategy\OriginNamingStrategy;

#[Uploadable(
    prefix: 'scores',
    namingStrategy: OriginNamingStrategy::class,
    behaviour: Behaviour::Keep,
    storage: 'archive',
)]
class Score
{
    // ...
}
```

### `#[UploadableProperty]`

Applied to file properties. Options:

| Option | Type | Description |
|---|---|---|
| `mappedBy` | `string` | Name of the string property that stores the relative file path |

The `mappedBy` property must exist on the same class and be a Doctrine-mapped column.

## Behaviour

The `Behaviour` enum controls what happens to files when an entity is updated or deleted:

- `Behaviour::Remove` (default) — old files are deleted from storage after the transaction that replaced or deleted them has committed (see "Deferred cleanup")
- `Behaviour::Keep` — old files remain in storage (useful for audit trails or versioning)
- `Behaviour::Archive` — old files are moved to a local archive directory before being removed from storage

### Archiving

When using `Behaviour::Archive`, files are downloaded from their storage backend (including S3) and saved to a local archive directory before deletion. Configure the archive path:

```yaml
chamber_orchestra_file:
    archive_path: '%kernel.project_dir%/var/archive'   # default
    storages:
        default:
            driver: file_system
            path: '%kernel.project_dir%/public/uploads'
            uri_prefix: '/uploads'
```

```php
#[Uploadable(behaviour: Behaviour::Archive, prefix: 'contracts')]
class Contract
{
    // Files are archived to var/archive/contracts/ before removal
}
```

### Deferred cleanup (transactional outbox)

Removal and archiving never run before the database transaction is committed. During a flush the old paths are
written to the `chamber_file_outbox` table inside the flush transaction, so a rolled-back transaction (an outer
`$em->beginTransaction()` included) leaves no row and the file stays untouched. Rows are processed only outside a
transaction, idempotently:

- right after a flush that committed (no outer transaction), in batches of up to 100 IDs. Each connection has a
  budget of 1000 attempted rows or 5 seconds per drain. The next drain or the command picks up remaining rows.
- at `kernel.terminate` / `console.terminate` for rows written inside an outer transaction that was committed later
  (best effort, free when nothing was written);
- by `bin/console chamber:file:outbox:process [--connection=name]` — run it from cron/supervisor as the guaranteed
  path and for retries.

On PostgreSQL each cleanup operation claims its lease and reads the current row in one
`UPDATE … RETURNING` statement on the primary. Other platforms read the row after a successful
conditional update. In both cases inline removal records the completed stage once, before
`PostRemoveEvent`, so a listener failure can be retried without removing the file again.

Versioned filesystem archives compare the open source handle's inode and size to the recorded identity before
opening the destination. Matching metadata still requires a full content hash check. The copy uses one read
buffer of at most 256 KiB and discards the partial file if the final identity differs.

`Outbox::drainAll()` checks a monotonic deadline before each batch and each row claim. A non-positive
`maxSeconds` or `maxRows` starts no work. A claim already in progress can exceed the time budget because the
operation must finish or be scheduled for retry. The command runs without either budget. For slow storage,
`outbox_worker_only` keeps cleanup off the request path.

To measure this behavior in a test checkout, run
`php tests/Benchmark/outbox_worker_bench.php inline budget 100 2 10` with `FILE_TEST_DB_URL` unset.
The benchmark uses a disposable SQLite database and 100 replacements, with 2 ms of simulated storage latency
and a 10 ms budget. It times the first drain and verifies that an unrestricted second drain completes the rest.

A storage failure is logged (`LoggerInterface`) and retried with exponential backoff (30 s doubling up to 1 h);
`attempts` and `last_error` are kept in the row.

A row is a durable, idempotent operation (the row `id` is its identity; `storage`, `path`, `uri` and the recorded
object `version` are its payload) that runs in recorded stages, each stage set once and never repeated by a retry,
whichever process (flush, terminate, the command) continues the row:

1. `archived` (archive rows): the file is copied to `<archive_path>/<operation id>/<path>`. The target belongs to the
   operation, so an archive of an older file with the same name is never taken for the copy; a failed copy leaves the
   source and no partial file and the row is retried.
2. `removed`: the file leaves the storage. The identity of the stored object (`VersionAwareStorageInterface`,
   implemented by the file system and S3 storages) is recorded when the row is written, inside the flush
   transaction. The archive copy and the removal are conditional on it, performed by the storage itself
   (`downloadIfVersion()` / `removeIfVersion()`), not a check followed by an unconditional call: S3 sends `If-Match`
   (ETag) or deletes exactly the recorded `VersionId`; the file system claims the file by an atomic rename, checks
   the identity (inode, size, content hash) on the claimed file and only then unlinks it, otherwise puts it back
   without overwriting. An object that took the name (also during a `PreRemoveEvent` listener) is left alone and
   the row goes straight to stage 3. If the identity lookup fails at enqueue (`'?'` in `version`), the original is
   unidentified and the file is left in the storage (logged), never removed later on the guess that whatever is
   there is the original. A storage without the capability keeps only the `removed` flag. A row is processed from
   its state read after it was claimed (`available_at` and the lease are checked by the claim), never from an
   earlier snapshot. Custom `VersionAwareStorageInterface` implementations must provide the two conditional methods.
3. `invalidated`: `FileInvalidationEvent` (operation id, storage, relative path, resolved path and URI, version) is
   dispatched; the image-bundle purges its variants from it. It needs no ORM entity, so it is delivered after a
   retry, from the command or another process as well. The row is deleted only after every listener returned; a
   failing listener leaves the row (with `removed = 1`) and the next attempt repeats just this stage, so listeners
   must be idempotent. Delivery is at-least-once, never promised exactly-once between the database and the storage.

`PreRemoveEvent`/`PostRemoveEvent` carry the entity and are therefore dispatched only while the originating entity is
still in memory (the process that flushed it); use `FileInvalidationEvent` for anything that must happen on every
removal. `bin/console chamber:file:outbox:process` drains batch after batch until no row is due (not only the first
100).

#### Worker-only mode (opt-in)

```yaml
chamber_orchestra_file:
    outbox_worker_only: true   # default: false (the behaviour described above, unchanged)
```

With `outbox_worker_only: true` a flush only writes the outbox row inside its transaction (an outer transaction
included: a rollback leaves no row and no cleanup). Neither the post-flush drain, nor `kernel.terminate`, nor
`console.terminate` processes anything in the originating process (`OutboxDrainSubscriber` is not registered), so a
request or job never waits for the storage removal/archive. The removal, the archive copy and the invalidation are
done only by `bin/console chamber:file:outbox:process [--connection=name]`, which you must run continuously (cron every
minute, a systemd timer or a supervisor loop); until it runs, replaced/deleted files stay in the storage and derived
data (image variants, CDN) stays valid. Recovery, retries with backoff, the identity (`version`) check and the stages
`archived` / `removed` / `invalidated` are the same code as in the inline mode. This only moves the cleanup off the
request path; the cleanup itself costs the same, and its latency becomes the age of the row in the queue plus the
processing time (monitor `SELECT min(created_at) FROM chamber_file_outbox`).

The mode keeps no state in the originating process: the `Outbox` holds no entity, row id or connection, so a
long-lived process (a messenger worker, a RoadRunner/FrankenPHP worker) does not accumulate entities of rows it wrote.

What the worker-only contract delivers:

| | inline (default) | worker-only |
| --- | --- | --- |
| `FileInvalidationEvent` (durable, at-least-once) | yes | yes, from the command |
| `PreRemoveEvent` / `PostRemoveEvent` | yes, while the entity is in memory | never: the command has no original entity |
| removal / archive of the file | after the commit, in the flushing process | only by the command |

Applications that listen to `PreRemoveEvent`/`PostRemoveEvent` must either stay in inline mode or move the logic to
`FileInvalidationEvent` (it carries the operation id, storage, relative and resolved path, URI and version, no entity).
Switching the mode needs no schema change; rows written in one mode are processed by the command of the other.

Not covered: a file uploaded for a transaction that is later rolled back stays in the storage as an orphan.

## Naming Strategies

### `HashingNamingStrategy` (default)

Generates a unique filename using MD5 hash with random bytes, preserving the guessed file extension:

```
a1b2c3d4e5f67890abcdef1234567890.pdf
```

### `OriginNamingStrategy`

Preserves the original filename as uploaded by the client. Automatically appends a version suffix (`_1`, `_2`, etc.) when a file with the same name already exists in the target directory:

```
moonlight_sonata.pdf
moonlight_sonata_1.pdf   # if moonlight_sonata.pdf already exists
moonlight_sonata_2.pdf   # if _1 also exists
```

### Custom Naming Strategy

Implement `NamingStrategyInterface`:

```php
use ChamberOrchestra\FileBundle\NamingStrategy\NamingStrategyInterface;
use Symfony\Component\HttpFoundation\File\File;

class TimestampNamingStrategy implements NamingStrategyInterface
{
    public function name(File $file, string $targetDir = ''): string
    {
        return \time() . '_' . \bin2hex(\random_bytes(4)) . '.' . $file->guessExtension();
    }
}
```

Then reference it in the attribute:

```php
#[Uploadable(namingStrategy: TimestampNamingStrategy::class)]
```

## Entity Traits

The bundle provides convenience traits for common file/image patterns:

```php
use ChamberOrchestra\FileBundle\Entity\FileTrait;
use ChamberOrchestra\FileBundle\Mapping\Attribute\Uploadable;

#[ORM\Entity]
#[Uploadable(prefix: 'recordings')]
class Recording
{
    use FileTrait; // adds $file + $filePath + getFile()

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;
}
```

Available traits:

| Trait | Properties | Nullable |
|---|---|---|
| `FileTrait` | `$file` / `$filePath` | Yes |
| `RequiredFileTrait` | `$file` / `$filePath` | No |
| `ImageTrait` | `$image` / `$imagePath` | Yes |
| `RequiredImageTrait` | `$image` / `$imagePath` | No |

## Multiple File Fields

An entity can have multiple uploadable properties:

```php
#[ORM\Entity]
#[Uploadable(prefix: 'compositions')]
class Composition
{
    #[UploadableProperty(mappedBy: 'scorePath')]
    private ?File $score = null;

    #[ORM\Column(nullable: true)]
    private ?string $scorePath = null;

    #[UploadableProperty(mappedBy: 'recordingPath')]
    private ?File $recording = null;

    #[ORM\Column(nullable: true)]
    private ?string $recordingPath = null;
}
```

## Doctrine Embeddables

The bundle supports uploadable fields inside Doctrine embeddables:

```php
#[ORM\Embeddable]
#[Uploadable(prefix: 'media')]
class MediaEmbed
{
    #[UploadableProperty(mappedBy: 'coverPath')]
    private ?File $cover = null;

    #[ORM\Column(nullable: true)]
    private ?string $coverPath = null;
}

#[ORM\Entity]
#[Uploadable]
class Album
{
    #[ORM\Embedded(class: MediaEmbed::class)]
    private MediaEmbed $media;
}
```

## Image Support

`Model\File` includes `ImageTrait` with image-specific helpers:

```php
$image = $album->getCover();

if ($image->isImage()) {
    $image->getWidth();           // 1920
    $image->getHeight();          // 1080
    $image->getRatio();           // 1.78
    $image->getOrientation();     // EXIF orientation value
    $image->getOrientationAngle(); // 90, 180, -90, or 0
    $image->getMetadata();        // Full EXIF data array
}
```

## Events

The bundle dispatches events around file upload and removal, allowing you to hook in for image processing, cache clearing, thumbnail cleanup, CDN invalidation, etc.

All events carry `$entity` — the entity object that triggered the event. This allows listeners to filter by entity type.

| Event | Dispatched |
|---|---|
| `PreUploadEvent` | Before a file is uploaded to storage |
| `PostUploadEvent` | After a file is uploaded to storage |
| `PreRemoveEvent` | Before a file is deleted from storage |
| `PostRemoveEvent` | After a file is deleted from storage (only with the live entity) |
| `FileInvalidationEvent` | A file left the storage (removed or archived); durable, entity-free, may repeat |

### Upload Events

Upload events carry `$entity`, `$file`, and `$fieldName`. Use `PostUploadEvent` for post-processing like image resizing:

```php
use ChamberOrchestra\FileBundle\Events\PostUploadEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener]
class ImageResizeListener
{
    public function __invoke(PostUploadEvent $event): void
    {
        // Only process images for specific entity types
        if (!$event->entity instanceof Album) {
            return;
        }

        if ($event->file->isImage()) {
            $this->resizer->resize($event->file->getPathname(), 1920, 1080);
        }
    }
}
```

### Removal Events

Removal events carry `$entity`, `$relativePath`, `$resolvedPath`, and `$resolvedUri`:

```php
use ChamberOrchestra\FileBundle\Events\PreRemoveEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener]
class ThumbnailCleanupListener
{
    public function __invoke(PreRemoveEvent $event): void
    {
        // Clear thumbnails for the file being removed
        $this->thumbnailService->purge($event->relativePath);
    }
}
```

## Form Type

The bundle provides a `FileType` form type for handling file uploads in Symfony forms. It is a compound form with a file input and an optional delete checkbox that preserves the original `Model\File` across submissions.

```bash
composer require symfony/form symfony/validator
```

### Basic Usage

```php
use ChamberOrchestra\FileBundle\Form\Type\FileType;

$builder->add('score', FileType::class);
```

### Options

| Option | Type | Default | Description |
|---|---|---|---|
| `multiple` | `bool` | `false` | Allow multiple file uploads |
| `mime_types` | `array` | `[]` | Allowed MIME types (sets `accept` attribute and validation); empty means any type except active content |
| `max_size` | `int\|string\|null` | `null` | Maximum size (`File` constraint, e.g. `2M`) |
| `extensions` | `array` | `[]` | Allowed extensions (`File` constraint) |
| `allow_active_content` | `bool` | `false` | Allow HTML/SVG/JS/script uploads (the storage must allow them too) |
| `required` | `bool` | `false` | Whether a file is required |
| `allow_delete` | `bool` | `true` | Show a delete checkbox (only when `required` is `false`) |
| `entry_options` | `array` | `[]` | Options passed to the inner Symfony `FileType` |
| `delete_options` | `array` | `[]` | Options passed to the delete `CheckboxType` |

### With MIME Type Restriction

```php
$builder->add('score', FileType::class, [
    'mime_types' => ['application/pdf'],
    'required' => true,
]);
```

### Template Variables

The form view exposes:
- `original_file` — the original `Model\File` instance (for displaying the current file)
- `allow_delete` — whether the delete checkbox is shown
- `multiple` — whether multiple uploads are allowed

## Serializer Integration

The bundle includes a Symfony Serializer normalizer for `Model\File` that outputs an absolute URL.

The normalizer uses the `APP_URL` environment variable as the base URL:

```php
$serializer->normalize($composition);
// "score" => "https://example.com/uploads/scores/a1b2c3.pdf"
```

When a file's URI is already an absolute URL (common with S3 or CDN storages), the normalizer returns it as-is without prepending the base:

```php
// S3 storage with no uri_prefix — URI is already absolute
$serializer->normalize($recording);
// "score" => "https://my-bucket.s3.amazonaws.com/scores/a1b2c3.pdf"

// Storage with CDN uri_prefix — URI is already absolute
// uri_prefix: 'https://cdn.example.com/uploads'
$serializer->normalize($recording);
// "score" => "https://cdn.example.com/uploads/scores/a1b2c3.pdf"
```

### CDN Support

To serve files through a CDN, set the storage's `uri_prefix` to the CDN base URL:

```yaml
chamber_orchestra_file:
    storages:
        default:
            driver: file_system
            path: '%kernel.project_dir%/public/uploads'
            uri_prefix: 'https://cdn.example.com/uploads'
```

Files will be injected with the CDN URL as their URI, and the serializer will pass it through unchanged.

## Security

The default storage path (`%kernel.project_dir%/public/uploads`) is inside the web root. If your web server is configured to execute scripts (PHP, Python, etc.) from that directory, an uploaded file could be executed via HTTP.

**Disable script execution** in your upload directories:

Nginx:

```nginx
location /uploads {
    location ~ \.(php|phtml|php[0-9])$ {
        deny all;
    }
}
```

Apache (`.htaccess` in the uploads directory):

```apache
<FilesMatch "\.(php|phtml|php[0-9])$">
    Require all denied
</FilesMatch>
```

Alternatively, store files **outside the web root** by using a storage path like `%kernel.project_dir%/var/files` with no `uri_prefix`, and serve them through a controller with access control.

## License

MIT License. See [LICENSE](LICENSE) for details.

## Upgrade notes (8.2)

- **Database: new table `chamber_file_outbox` (required, breaking).** Flushes that replace or delete a file of an
  `#[Uploadable]` entity (`Behaviour::Remove`/`Archive`) fail until the table exists. The table is part of the
  Doctrine schema (`postGenerateSchema`): run `bin/console doctrine:migrations:diff` and apply the generated migration
  as usual, or create it manually (PostgreSQL):

  ```sql
  CREATE TABLE chamber_file_outbox (
      id VARCHAR(32) NOT NULL, operation VARCHAR(16) NOT NULL, storage VARCHAR(255) NOT NULL,
      entity_class VARCHAR(255) NOT NULL, path TEXT NOT NULL, removed INT DEFAULT 0 NOT NULL, attempts INT DEFAULT 0 NOT NULL,
      available_at BIGINT DEFAULT 0 NOT NULL, locked_until BIGINT DEFAULT 0 NOT NULL,
      created_at BIGINT NOT NULL, last_error TEXT DEFAULT NULL, PRIMARY KEY(id));
  CREATE INDEX idx_chamber_file_outbox_available ON chamber_file_outbox (available_at);
  ```

  With several entity managers the table is added to every managed schema; use the connection that owns the
  uploadable entities for the command (`--connection`).
- **Uploads of active content are refused** (HTML, SVG, JS, PHP and other server scripts, judged by every file-name
  part, the sniffed type and extension) by `FileType` and by the `Handler`. Opt in per storage with
  `allow_active_content: true` (and for a form with `'allow_active_content' => true`). `FileType` also gained
  `max_size` and `extensions` options; its `File` constraint is now always present.
- **No overwrite**: S3 uploads send `If-None-Match: *`; on a taken key (HTTP 412/409) the name gets a random
  `_xxxxxxxx` suffix. The S3 service must support conditional writes (AWS S3 and recent MinIO do); a service that
  ignores the header cannot be protected. The file system storage reserves the name atomically.
- **Cleanup retries are safe.** The outbox row records (`removed`) that the file already left the storage, so a retry
  after a failing `PostRemoveEvent` listener never deletes a newer file that reused the name
  (`OriginNamingStrategy`). `FileSystemStorage::remove()` now throws when `unlink` fails (a missing file still returns
  `false`), so the outbox retries instead of dropping the row and orphaning the file.
- `http.forbid_reuse` (default `true`, the previous behaviour) separates connection reuse from the timeouts.
- `FileSubscriber` takes the `Outbox` as its second constructor argument and `Handler` an optional list of storages
  allowed to publish active content as its fourth.

## Upgrade notes (ownership-checked removal)

- **Storages that report a version must implement `removeIfVersion()` and `downloadIfVersion()`** (breaking for
  custom `VersionAwareStorageInterface` implementations).
- **Drain the outbox before upgrading.** The file identity on the file system is now `inode-size-xxh128` of the content
  (it was `inode-size-mtime`). A row queued by an earlier release no longer matches its file and is closed as "ownership
  lost" with a warning; the file stays. Rows with a `NULL` version are treated the same way: an unknown identity is
  never removed. Run `bin/console chamber:file:outbox:process` until it is empty, then deploy.
- The identity hashes the whole file, inside the flush transaction that queues the removal: for very large files
  (video) expect that read to take time. An unreadable file gets an unknown identity and is kept.
- `PreRemoveEvent` is dispatched before the ownership of the name is checked; `PostRemoveEvent` only after a removal
  that really happened. A `PreRemoveEvent` listener must therefore not delete derived data irreversibly: when the name
  turned out to belong to a newer file, the removal is skipped but the listener has already run.
- On an S3-compatible storage without versioning the identity is the ETag, so a replacement with identical content is
  indistinguishable; with versioning the removal deletes that exact version (not a delete marker). The storage must
  support conditional `DeleteObject` (`If-Match`).

## Upgrade notes (outbox stages)

- **Database: new columns of `chamber_file_outbox` (required).** The outbox reads and writes `uri`, `version`,
  `archived` and `invalidated`; flushes and `chamber:file:outbox:process` fail until they exist. Generate the
  migration with `bin/console doctrine:migrations:diff` or run (PostgreSQL), nothing is applied by the bundle:

  ```sql
  ALTER TABLE chamber_file_outbox ADD uri TEXT DEFAULT NULL;
  ALTER TABLE chamber_file_outbox ADD version VARCHAR(255) DEFAULT NULL;
  ALTER TABLE chamber_file_outbox ADD archived INT DEFAULT 0 NOT NULL;
  ALTER TABLE chamber_file_outbox ADD invalidated INT DEFAULT 0 NOT NULL;
  ```

  Rows written by 8.2.0 get `invalidated = 0`: their derived data is invalidated once when they are processed (also
  those with `removed = 1` whose listener had failed).
- **Archive layout changed**: files are archived to `<archive_path>/<operation id>/<relative path>` instead of
  `<archive_path>/<relative path>`; existing archives are not moved. `Handler::archive()` keeps its name and
  gained an optional operation id; `Handler::copyToArchive()` is the copy stage.
- New `FileInvalidationEvent`; listeners that purge derived data should move from `PostRemoveEvent` to it
  (image-bundle does). New optional `VersionAwareStorageInterface`; custom storages may implement it.
  `Outbox::drainAll()` is used by the command.

## Upgrade notes (8.2.1)

- No schema change. The `version` column (see "outbox stages") is now filled when the row is written (inside the flush
  transaction) instead of at the first attempt; rows written before the upgrade keep the old behaviour.
- `Outbox::drainAll()` takes optional `$maxRows` and `$maxSeconds` budgets; the post-flush/terminate drain uses it
  (1000 rows / 5 s) instead of a single batch of 100.
- An archive row whose source is already missing, or was replaced by another object, no longer retries forever: the
  copy and removal are skipped and the row completes with the invalidation.
- Concurrent processors: the claim also requires `available_at <= now` and the claimed row is re-read, so a row that
  another processor handled meanwhile is not repeated from a stale snapshot.

## Upgrade notes (8.2.3)

- **S3:** the version id `null` of a bucket with suspended versioning is reused by every replacement, so it is no longer
  treated as unique: the removal keeps the ETag precondition (`If-Match`) for it, like on an unversioned bucket.
  A recorded identity with an empty ETag and the version id `null` is refused instead of deleted.
- **File system:** `removeIfVersion()` is crash-safe now. The identity of the name is checked before anything is moved;
  the file is then claimed under one deterministic name in the reserved directory `<root>/.file-bundle-claims/`
  (`xxh128` of the path; created lazily, same file system, so the rename stays atomic), apart from user files, so a user
  file such as `report.pdf.removing` never collides with a claim. The directory name is refused by `resolvePath()` and
  `upload()`, so it is never served as user content. The file is checked again on the claim. A process that dies in between leaves the file under its name or under the claim; the
  next attempt finds the claim, unlinks it if it is the expected file, otherwise puts it back. Putting back is only
  done by an exclusive hard link, never over a file that took the name: if that is impossible (name taken, or a file
  system without hard links) the claim stays and `OwnershipLostException` names it. Claims left by 8.2.3 (`<path>.removing`) and by earlier
  releases (`<path>.<12 hex>.removing`) are not recognised any more: look for them after an incident and restore or delete them by hand.
