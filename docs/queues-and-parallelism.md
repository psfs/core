<!-- breadcrumb:start -->
[Home](./README.md) › [Guides](./README.md#guides) › Queues and parallelism
<!-- breadcrumb:end -->

# PSFS Queues and Parallelism

Status: operational guide
Scope: module queue jobs, module console commands, persistent backends, workers and parallel execution

## 1) The two module entry points

PSFS separates the console command from the asynchronous job it schedules:

| Location | Responsibility |
|---|---|
| `src/<Module>/Command/` | Register module-specific Symfony Console commands. PSFS loads PHP files under this directory when building `src/bin/psfs`. |
| `src/<Module>/Queue/` | Define asynchronous job classes. `JobRegistry` discovers PHP classes under directories named `Queue` beneath `CORE_DIR`. |

A command is a CLI entry point. A queue job is the serializable unit of work consumed later by a worker. Keep business rules in `Services/`; have commands and jobs call those services instead of duplicating the rules.

The module generator creates `Command/`. It does not currently create `Queue/`; create that directory in a module when it needs queue jobs.

## 2) Define a queue job

Each concrete job implements `QueueJobInterface`:

- `code()` returns a stable, unique job code used for dispatch and registry lookup.
- `fromPayload()` validates and builds the job from the serialized payload. Throw `InvalidJobPayloadException` or `InvalidArgumentException` for invalid input.
- `handle()` performs the work, usually by calling a domain service.

Keep one concrete job class in each PHP file below the module's `Queue/` directory. Use a namespace the project autoloader can resolve. Avoid putting jobs under `Command/`: the console loader and the job registry discover different folders.

<!-- example-only -->
```php
<?php

namespace YourProject\Reports\Queue;

use PSFS\base\queue\InvalidJobPayloadException;
use PSFS\base\queue\QueueJobInterface;

final class GenerateReportJob implements QueueJobInterface
{
    private function __construct(private readonly string $reportId)
    {
    }

    public static function code(): string
    {
        return 'reports.generate';
    }

    public static function fromPayload(array $payload): self
    {
        $reportId = $payload['reportId'] ?? null;
        if (!is_string($reportId) || '' === trim($reportId)) {
            throw new InvalidJobPayloadException('A non-empty reportId is required.');
        }

        return new self($reportId);
    }

    public function handle(): void
    {
        // Resolve/call the module's report service and generate this report.
    }
}
```

Only put data needed to reconstruct the job in the payload: strings, numbers, booleans, arrays and null. Do not serialize service objects, database connections, HTTP requests or Propel model instances. Keep effects safe to repeat where possible; separate commands can enqueue equivalent work, and several workers may execute jobs concurrently.

## 3) Register a module console command

`src/command/PSFSConsole.php` scans each module's `Command/` tree for PHP files. It includes each file with the active Symfony Console application available as `$console`. A module command file must add its command to that application; a class definition by itself does not register a command.

Follow the existing loader pattern and put the Symfony `Command` class in the module's command code. The registration file can be small:

<!-- example-only -->
```php
<?php

use Symfony\Component\Console\Application;
use YourProject\Reports\Command\DispatchReportCommand;

if (!isset($console)) {
    $console = new Application();
}

$console->add(new DispatchReportCommand());
```

PSFS includes module command files through its legacy command adapter. Keep registration files declarative: register the command and return. Put option parsing and orchestration in the command class, and domain rules in `Services/`.

## 4) Dispatch a job

### From the built-in CLI command

`psfs:queue:dispatch` validates that the job code is registered, then enqueues the JSON payload. If `--queue` is omitted, the job code is also the queue name.

<!-- example-only -->
```bash
docker exec psfs-php-1 php src/bin/psfs psfs:queue:dispatch \
  --code=reports.generate \
  --queue=reports \
  --payload='{"reportId":"RPT-123"}'
```

### From application code

For a module command or service that needs to enqueue work, use `QueueDispatcher` with the persistent backend and registry:

<!-- example-only -->
```php
use PSFS\base\queue\JobRegistry;
use PSFS\base\queue\QueueBackendFactory;
use PSFS\base\queue\QueueDispatcher;

$dispatcher = new QueueDispatcher(
    QueueBackendFactory::createPersistent(),
    new JobRegistry()
);

$dispatcher->dispatch(
    'reports.generate',
    ['reportId' => 'RPT-123'],
    'reports'
);
```

Dispatch returns `false` if the selected persistent queue cannot accept the message. Handle that result in the caller and make the failure visible.

## 5) Consume jobs

Run one worker to consume a queue. `--max-jobs=0` means no job limit; `--stop-when-empty=1` makes the worker exit when no message is available.

<!-- example-only -->
```bash
docker exec psfs-php-1 php src/bin/psfs psfs:queue:work \
  --queue=reports \
  --max-jobs=100 \
  --idle-sleep=200000 \
  --stop-when-empty=1
```

For a long-running worker, omit the stop flag or set it to `0`. When the queue is empty, it sleeps for `--idle-sleep` microseconds (minimum 1,000) and polls again. Use a process supervisor or your deployment's service manager to keep production workers alive and restart them when needed.

## 6) Run multiple workers

`psfs:queue:run-parallel` starts several independent `psfs:queue:work` processes for the same queue. Each worker competes to dequeue the next available message; this is parallel consumption of one queue, not a guarantee that jobs finish in enqueue order.

<!-- example-only -->
```bash
docker exec psfs-php-1 php src/bin/psfs psfs:queue:run-parallel \
  --queue=reports \
  --workers=4 \
  --max-jobs=100 \
  --idle-sleep=200000 \
  --stop-when-empty=1
```

`--max-jobs` applies per worker. `--workers` is clamped to at least one. Parallel mode requires PHP `proc_open` and a CLI runtime that can launch child processes. Choose the worker count based on available CPU, memory, database connections and downstream service limits; each child is a separate PHP process.

Use one worker when jobs must be serialized. If different workloads need different concurrency or latency, dispatch them to separate queue names and run separate worker groups.

## 7) Backends and delivery behavior

`QueueBackendFactory::createPersistent()` composes Redis as the primary backend with a file queue as fallback. The file queue path is configurable with `job.queue.file.path` and defaults to `cache/queue`. Redis uses `job.queue.redis.prefix` for its key prefix and reads its connection settings from `PSFS_REDIS_HOST`, `PSFS_REDIS_PORT`, `PSFS_REDIS_TIMEOUT` or the corresponding Redis config values. Set the Redis host to an address reachable from the PHP container.

When Redis is unavailable, new messages are written to the file fallback. Consumers drain Redis first and then the file fallback; Redis reconnection is throttled to one attempt every five seconds. Keep the fallback path on storage that survives PHP worker restarts and is writable by the PHP user. Do not assume that Redis and file-backed messages share a single global ordering.

The current `QueueWorker` removes a message before executing it. If `handle()` throws, the worker logs the failure and continues; it does not automatically retry or dead-letter that message. The built-in worker command still exits successfully after logging handler failures, so monitor worker output/logs rather than relying only on its process exit status. Implement explicit retry/dead-letter behavior when required, and make the business operation idempotent to protect against duplicate dispatches.

`SyncJobQueue` is an in-memory backend intended for tests and same-process flows. It is not persistent and cannot share messages with separate worker processes.

## 8) Validation and troubleshooting

<!-- example-only -->
```bash
docker exec psfs-php-1 php src/bin/psfs list
docker exec psfs-php-1 php src/bin/psfs psfs:queue:dispatch --code=reports.generate --payload='{"reportId":"RPT-123"}'
docker exec psfs-php-1 php src/bin/psfs psfs:queue:work --queue=reports --max-jobs=1 --stop-when-empty=1
```

- `Queue job "..." is not registered`: check that the class implements `QueueJobInterface`, its `code()` is unique, its file is below a discovered `Queue/` directory, and its namespace autoloads.
- The worker exits without running the message: dispatch and consume with the same queue name; when omitted at dispatch, the queue defaults to the job code.
- Parallel execution cannot start: verify `proc_open` is enabled and run the command in the PHP CLI container.
- A handler failed: inspect PSFS logs and the worker output. The built-in worker does not retry the dequeued message.

## 9) Source references

- `src/base/queue/QueueJobInterface.php`
- `src/base/queue/JobRegistry.php`
- `src/base/queue/QueueDispatcher.php`
- `src/base/queue/QueueWorker.php`
- `src/base/queue/QueueBackendFactory.php`
- `src/base/queue/ParallelQueueRunner.php`
- `src/base/command/console/QueueDispatchCommand.php`
- `src/base/command/console/QueueWorkCommand.php`
- `src/base/command/console/QueueRunParallelCommand.php`
- `src/command/PSFSConsole.php`
- `tests/base/queue/`
- `tests/base/command/console/QueueCommandsTest.php`

<!-- nav:start -->
---

← Previous: [Operations playbook](./operations.md) · Next: [DTO validation engine](./dto-validation.md) →
<!-- nav:end -->
