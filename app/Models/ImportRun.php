<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — ImportRun
//  Location: app/Models/ImportRun.php
//
//  One Excel upload to a settings list. See the migration
//  (create_import_runs_table) for the columns.
//
//  Deliberately NOT BelongsToCompany: the job that works on it runs
//  in a queue worker where nobody is signed in, so that automatic
//  filter would be off anyway. Every query here names company_id.
// ══════════════════════════════════════════════════════════════════
class ImportRun extends Model
{
    public const PENDING           = 'pending';
    public const VALIDATING        = 'validating';
    public const SAVING            = 'saving';
    public const COMPLETED         = 'completed';
    public const FAILED_VALIDATION = 'failed_validation';
    public const FAILED            = 'failed';

    /** States in which a job still owns the run. */
    public const ACTIVE = [self::PENDING, self::VALIDATING, self::SAVING];

    /**
     * A run that has been validating or saving for this long without
     * a write has lost its worker (crash, deploy restart).
     */
    public const STALE_AFTER_MINUTES = 15;

    /**
     * A pending run waits for a free worker, which can take a while
     * behind other jobs. After this long its job was lost (the queue
     * was cleared), and the run would otherwise block the list for
     * good. If the job does turn up later, its claim on the run fails
     * and it does nothing.
     */
    public const PENDING_STALE_AFTER_MINUTES = 60;

    /** Only the first errors are kept; error_count has the real total. */
    public const MAX_STORED_ERRORS = 500;

    protected $fillable = [
        'company_id', 'user_id', 'entity', 'file_path', 'original_name',
        'status', 'total_rows', 'processed_rows', 'errors', 'error_count', 'failure_message',
    ];

    protected $casts = [
        'errors'         => 'array',
        'total_rows'     => 'integer',
        'processed_rows' => 'integer',
        'error_count'    => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopeActiveFor(Builder $query, int $companyId, string $entity): Builder
    {
        return $query->where('company_id', $companyId)
            ->where('entity', $entity)
            ->whereIn('status', self::ACTIVE);
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE, true);
    }

    /**
     * Mark a run whose worker died as failed, so the one-at-a-time
     * rule stops blocking new uploads. Returns the fresh state.
     */
    public function failIfStale(): self
    {
        $minutes = match ($this->status) {
            self::PENDING                  => self::PENDING_STALE_AFTER_MINUTES,
            self::VALIDATING, self::SAVING => self::STALE_AFTER_MINUTES,
            default                        => null,
        };

        if ($minutes !== null && $this->updated_at?->lt(now()->subMinutes($minutes))) {
            $closed = static::query()
                ->whereKey($this->id)
                ->where('status', $this->status)
                ->update(['status' => self::FAILED, 'failure_message' => 'stale', 'updated_at' => now()]);

            // A lost job never reaches the code that deletes the file.
            if ($closed && $this->status === self::PENDING) {
                Storage::disk('local')->delete($this->file_path);
            }

            $this->refresh();
        }

        return $this;
    }

    /** What the upload dialog needs. */
    public function toStatusArray(): array
    {
        return [
            'id'             => $this->id,
            'entity'         => $this->entity,
            'status'         => $this->status,
            'file_name'      => $this->original_name,
            'total_rows'     => $this->total_rows,
            'processed_rows' => $this->processed_rows,
            'error_count'    => $this->error_count,
            'errors'         => $this->status === self::FAILED_VALIDATION ? ($this->errors ?? []) : [],
        ];
    }
}
