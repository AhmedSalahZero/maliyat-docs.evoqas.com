<?php

namespace App\Jobs;

use App\Models\Company;
use App\Models\ImportRun;
use App\Models\User;
use App\Support\Imports\BadCell;
use App\Support\Imports\EntityImporter;
use App\Support\Imports\ImporterRegistry;
use App\Support\Imports\ImportFileException;
use App\Support\Imports\SheetReader;
use App\Support\NameNormalizer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Throwable;

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — ProcessImportJob
//  Location: app/Jobs/ProcessImportJob.php
//
//  Checks every row of an uploaded settings list, and saves the
//  file only when every row passed. One bad row means nothing is
//  saved; the user gets each problem with its row, column and
//  reason (ImportRun::errors).
//
//  Runs in a queue worker, where nobody is signed in, so:
//    - the BelongsToCompany filter is off: every query names
//      company_id itself;
//    - the locale is the app default: it is set to the uploader's
//      language for the messages, then put back.
//
//  The run is claimed with a conditional update (pending →
//  validating), so a job delivered twice does nothing the second
//  time, and saving starts only if the run is still validating.
// ══════════════════════════════════════════════════════════════════
class ProcessImportJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /**
     * Under the database queue's default retry_after (90), so the
     * queue never hands a job that is still running to a second
     * worker, even on a server whose .env does not raise it. The
     * largest file allowed (5000 rows) takes a few seconds.
     */
    public int $timeout = 80;

    public bool $failOnTimeout = true;

    /** How often (in rows) the progress bar is updated. */
    private const PROGRESS_EVERY = 50;

    public function __construct(public readonly int $runId) {}

    public function handle(): void
    {
        $claimed = ImportRun::query()
            ->whereKey($this->runId)
            ->where('status', ImportRun::PENDING)
            ->update(['status' => ImportRun::VALIDATING, 'updated_at' => now()]);

        if ($claimed === 0) {
            return;
        }

        $run      = ImportRun::query()->findOrFail($this->runId);
        $company  = Company::query()->findOrFail($run->company_id);
        $user     = User::query()->find($run->user_id);
        $importer = app(ImporterRegistry::class)->get($run->entity);

        $previousLocale = App::getLocale();
        App::setLocale($user?->language ?: config('app.locale'));

        try {
            $this->process($run, $company, $user, $importer);
        } catch (Throwable $e) {
            report($e);
            $this->finish($run, ['status' => ImportRun::FAILED, 'failure_message' => mb_substr($e->getMessage(), 0, 250)]);
        } finally {
            App::setLocale($previousLocale);
            Storage::disk('local')->delete($run->file_path);
        }
    }

    /**
     * The worker died or timed out. Release the one-at-a-time rule.
     */
    public function failed(?Throwable $e): void
    {
        $run = ImportRun::query()->find($this->runId);

        if ($run) {
            $this->finish($run, ['status' => ImportRun::FAILED, 'failure_message' => 'worker']);
            Storage::disk('local')->delete($run->file_path);
        }
    }

    private function process(ImportRun $run, Company $company, ?User $user, EntityImporter $importer): void
    {
        $columns = $importer->columns($company);

        try {
            $rows = app(SheetReader::class)->read(Storage::disk('local')->path($run->file_path), $columns);
        } catch (ImportFileException $e) {
            $this->failValidation($run, [[
                'row' => $e->row, 'column' => $e->column, 'value' => null, 'message' => $e->getMessage(),
            ]], 0);

            return;
        }

        $run->forceFill(['total_rows' => count($rows), 'processed_rows' => 0])->save();

        $labels   = collect($columns)->mapWithKeys(fn ($column) => [$column->key => $column->label()])->all();
        $rules    = $importer->rules($user ?? new User(['company_id' => $company->id]), $company);
        $messages = $importer->messages($company);
        $taken    = $importer->takenKeys($company->id);
        $reserved = $importer->reservedKeys();
        $firstRow = [];
        $errors   = [];
        $valid    = [];
        $checked  = 0;

        foreach ($rows as $rowNumber => $cells) {
            $rowErrors = $this->badCells($rowNumber, $cells, $labels);

            if ($rowErrors === []) {
                $prepared  = $importer->prepare($cells, $company);
                $validator = Validator::make($prepared, $rules, $messages, $labels);

                foreach ($validator->errors()->messages() as $field => $fieldMessages) {
                    $rowErrors[] = $this->error($rowNumber, $labels[$field] ?? $field, $cells[$field] ?? null, $fieldMessages[0]);
                }

                $name = $prepared['name'] ?? null;
                if ($name !== null && $rowErrors === []) {
                    $key = $importer->rowKey($prepared);

                    if (isset($firstRow[$key])) {
                        $rowErrors[] = $this->error($rowNumber, $labels['name'], $cells['name'], __('imports.errors.duplicate_in_file', ['row' => $firstRow[$key]]));
                    } elseif (isset($reserved[NameNormalizer::key($name)])) {
                        $rowErrors[] = $this->error($rowNumber, $labels['name'], $cells['name'], __('imports.errors.reserved_name', ['name' => $name]));
                    } elseif (isset($taken[$key])) {
                        $rowErrors[] = $this->error($rowNumber, $labels['name'], $cells['name'], __($importer->duplicateMessageKey(), ['name' => $name]));
                    }

                    $firstRow[$key] ??= $rowNumber;
                }
            }

            if ($rowErrors) {
                array_push($errors, ...$rowErrors);
            } else {
                $valid[$rowNumber] = $prepared;
            }

            if (++$checked % self::PROGRESS_EVERY === 0) {
                ImportRun::query()->whereKey($run->id)->update(['processed_rows' => $checked, 'updated_at' => now()]);
            }
        }

        if ($errors) {
            $this->failValidation($run, $errors, $checked);

            return;
        }

        $this->save($run, $company, $importer, $valid, $labels['name']);
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function save(ImportRun $run, Company $company, EntityImporter $importer, array $rows, string $nameLabel): void
    {
        $started = ImportRun::query()
            ->whereKey($run->id)
            ->where('status', ImportRun::VALIDATING)
            ->update(['status' => ImportRun::SAVING, 'processed_rows' => count($rows), 'updated_at' => now()]);

        if ($started === 0) {
            return;
        }

        $clashes = DB::transaction(function () use ($company, $importer, $rows, $nameLabel) {
            // Two imports of the same company saving at once queue up
            // here, so the second sees the first one's names.
            Company::query()->whereKey($company->id)->lockForUpdate()->first();

            // A name added by hand while the file was being checked.
            $taken   = $importer->takenKeys($company->id);
            $clashes = [];
            foreach ($rows as $rowNumber => $row) {
                if (isset($taken[$importer->rowKey($row)])) {
                    $clashes[] = $this->error($rowNumber, $nameLabel, $row['name'], __($importer->duplicateMessageKey(), ['name' => $row['name']]));
                }
            }

            if ($clashes) {
                return $clashes;
            }

            foreach ($rows as $row) {
                $importer->persist($row, $company->id);
            }

            return [];
        });

        if ($clashes) {
            $this->failValidation($run, $clashes, count($rows));

            return;
        }

        $this->finish($run, ['status' => ImportRun::COMPLETED, 'processed_rows' => count($rows)]);
    }

    /**
     * A cell showing an Excel error, reported instead of the row's
     * other checks: its real value is unknown.
     *
     * @param  array<string, string|BadCell|null>  $cells
     * @param  array<string, string>  $labels
     */
    private function badCells(int $rowNumber, array $cells, array $labels): array
    {
        $errors = [];

        foreach ($cells as $key => $value) {
            if ($value instanceof BadCell) {
                $errors[] = $this->error($rowNumber, $labels[$key] ?? $key, $value->shown, __('imports.errors.cell_error'));
            }
        }

        return $errors;
    }

    private function error(int $row, ?string $column, mixed $value, string $message): array
    {
        return ['row' => $row, 'column' => $column, 'value' => $value, 'message' => $message];
    }

    private function failValidation(ImportRun $run, array $errors, int $checked): void
    {
        usort($errors, fn ($a, $b) => $a['row'] <=> $b['row']);

        $this->finish($run, [
            'status'         => ImportRun::FAILED_VALIDATION,
            'errors'         => array_slice($errors, 0, ImportRun::MAX_STORED_ERRORS),
            'error_count'    => count($errors),
            'processed_rows' => $checked,
        ]);
    }

    /**
     * Write a final state, only while the run is still owned by a job
     * (a stale-run sweep may already have closed it).
     */
    private function finish(ImportRun $run, array $values): void
    {
        $values['updated_at'] = now();

        if (isset($values['errors'])) {
            $values['errors'] = json_encode($values['errors'], JSON_UNESCAPED_UNICODE);
        }

        ImportRun::query()
            ->whereKey($run->id)
            ->whereIn('status', ImportRun::ACTIVE)
            ->update($values);
    }
}
