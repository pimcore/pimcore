---
title: Job Runs
description: Manage job run state, logging, cancellation, and rerun.
---

# Job Runs

Job runs store information about each execution of a job.
Use [`Pimcore\Bundle\GenericExecutionEngineBundle\Repository\JobRunRepositoryInterface`]
for all CRUD operations on job runs.

## Localization of Current Message

The current message of a job run supports localization. In the user interface,
the message is translated into the user's language.
The `JobRunRepository` provides a `updateLogLocalized` method that writes
the untranslated message to the job run object and adds an English translation
to the job run log, based on the execution context.

Pass the `message` parameter to the method. Translate it using Pimcore's
`Translations` menu by selecting your custom domain,
or add a translation directly in the corresponding `your-domain.<language>.yaml` file.

:::info
By default, the `admin` domain handles translations. To use a different domain,
set it in the `pimcore_generic_execution_engine` configuration.
:::

Example:
```php
$this->jobRunRepository->updateLogLocalized(
    $jobRun, 'pimcore_copilot_job_execution_job_cancelled', ['%job_run_id%' => $jobRun->getId()]
);
```

## Job Name and Lookup by Name

`JobRun::getJobName()` returns the name of the job the run belongs to, or `null` if the run has no job. The name does
not change during the life of a run.

`JobRunRepositoryInterface::getLastJobRunByName()` returns the most recently modified job run of a job:

```php
$jobRun = $this->jobRunRepository->getLastJobRunByName('my_job_name');
```

The method matches the job's own name only: step names are not searched and `%` and `_` are ordinary characters. For
job runs with a stored `jobName`, the comparison is byte for byte, so case, accents and trailing spaces make names
distinct. Names with characters that are escaped in the stored job, such as `Feed/Sync` or `Äpfel`, are found.

The lookup is indexed through the `jobName` column that the migration
`Pimcore\Bundle\GenericExecutionEngineBundle\Migrations\Version20261201000000` adds. Before the migration has run,
and for job runs without a stored name (names longer than 255 characters, or rows written by code that was not yet
updated), the lookup falls back to matching the serialized job. That is slower on large tables and compares with the
table collation, which ignores case, accents and trailing spaces, so a run whose name differs only in these can be
found.

The `jobName` column and its indexes are not part of the Doctrine mapping. `doctrine:schema:update` would drop them,
and the lookup would then fall back to the slower query on the serialized job.

## Accessing JobStep in Handler

Access the `JobStep` object in a handler via the job run's step list.
This is useful for reading step configuration at runtime.

```php
$jobRun = $this->getJobRun($message);
$steps = $jobRun->getJob()?->getSteps();
if($steps !== null) {
    $step = $steps[$jobRun->getCurrentStep()] ?? null;
    if($step) {
        return $step->getSelectionProcessingMode();
    }
}
```

## Cancel Job Run

Cancel a job run via `JobExecutionAgentInterface::cancelJobRun()`:

```php
$jobExecutionAgent->cancelJobRun($jobRun->getId());
```

The state changes to `cancelled` and execution stops.

## Rerun Job Run

Rerun a job run via `JobExecutionAgentInterface::rerunJobRun()`:

```php
$jobExecutionAgent->rerunJobRun($jobRun->getId(), $ownerId);
```

The state resets to `running` and execution restarts.

## Cancel Single Steps

Cancelling individual steps is not supported.
Cancel only the entire job run.

## Job Run States

| State | Description |
|-------|-------------|
| `running` | Currently executing |
| `failed` | Execution failed, e.g. stopped on the first error or all elements failed |
| `finished` | Completed successfully |
| `cancelled` | Cancelled by user |
| `finished_with_errors` | Completed with one or more errors (some elements failed, others succeeded) |

## Adding Additional Log Entries

Inject `JobRunExtractorInterface` and use `logMessageToJobRun` to add
custom log entries, for example to explain why a job run failed or was cancelled:

```php
 $this->jobRunExtractor->logMessageToJobRun(
            $jobRun,
            'translation_key',
            [
                '%param1%' => $var1,
                '%param2%' => $var2
            ]
);
```

## Job Run Error Logs

Job run error logs store detailed log information per job run.
Use [`Pimcore\Bundle\GenericExecutionEngineBundle\Repository\JobRunErrorLogRepositoryInterface`]
for CRUD operations on these logs.
