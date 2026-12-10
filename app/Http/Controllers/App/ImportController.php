<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Http\Requests\App\ImportUploadRequest;
use App\Jobs\ProcessImportJob;
use App\Models\Company;
use App\Models\ImportRun;
use App\Support\Imports\ImporterRegistry;
use App\Support\Imports\TemplateBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Throwable;
use Symfony\Component\HttpFoundation\StreamedResponse;

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — ImportController
//  Location: app/Http/Controllers/App/ImportController.php
//
//  Excel import for the settings lists (customers, vendors, owners,
//  items): the template, the upload, and the status the upload
//  dialog polls. The checking and saving happen in ProcessImportJob.
//
//  One import per company and list at a time. The check and the
//  insert of the new run happen under a cache lock, so a double
//  click cannot start two.
// ══════════════════════════════════════════════════════════════════
class ImportController extends Controller
{
    /** Failed runs older than this are no longer offered after a reload. */
    private const RECENT_HOURS = 24;

    public function __construct(private readonly ImporterRegistry $registry) {}

    public function template(Request $request, string $entity, TemplateBuilder $builder): StreamedResponse
    {
        abort_unless($this->registry->has($entity), 404);

        // The language the person SEES on screen. The app remembers it in
        // the browser, which can differ from the copy saved on the server
        // (another device, a toggle that never reached the server), so the
        // download link sends it along. Anything else falls back to the
        // saved language.
        $lang = $request->query('lang');
        if (in_array($lang, ['en', 'ar'], true)) {
            app()->setLocale($lang);
        }

        $company = Company::query()->findOrFail($request->user()->company_id);

        return $builder->download($entity, $this->registry->get($entity), $company);
    }

    public function store(ImportUploadRequest $request, string $entity): JsonResponse
    {
        abort_unless($this->registry->has($entity), 404);

        $user      = $request->user();
        $companyId = (int) $user->company_id;

        return Cache::lock("import:{$companyId}:{$entity}", 30)->block(10, function () use ($request, $entity, $user, $companyId) {
            $running = ImportRun::query()->activeFor($companyId, $entity)->latest('id')->first()?->failIfStale();

            if ($running?->isActive()) {
                return response()->json([
                    'message' => __('imports.errors.already_running'),
                    'id'      => $running->id,
                ], 409);
            }

            $file = $request->file('file');
            $path = $file->store("imports/{$companyId}", 'local');

            $run = ImportRun::query()->create([
                'company_id'    => $companyId,
                'user_id'       => $user->id,
                'entity'        => $entity,
                'file_path'     => $path,
                'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
                'status'        => ImportRun::PENDING,
            ]);

            try {
                ProcessImportJob::dispatch($run->id)->afterCommit();
            } catch (Throwable $e) {
                // Left pending, the run would block this list for good.
                report($e);
                $run->forceFill(['status' => ImportRun::FAILED, 'failure_message' => 'queue'])->save();
                Storage::disk('local')->delete($path);

                return response()->json(['message' => __('imports.errors.queue_unavailable')], 503);
            }

            return response()->json(['id' => $run->id], 201);
        });
    }

    public function show(Request $request, ImportRun $importRun): JsonResponse
    {
        abort_unless($importRun->company_id === (int) $request->user()->company_id, 404);

        return response()->json($importRun->failIfStale()->toStatusArray());
    }

    /**
     * The run to show again after a reload: one still working, or one
     * that failed in the last day (so its errors are not lost).
     */
    public function latest(Request $request, string $entity): JsonResponse|Response
    {
        abort_unless($this->registry->has($entity), 404);

        $run = ImportRun::query()
            ->where('company_id', $request->user()->company_id)
            ->where('entity', $entity)
            ->latest('id')
            ->first()
            ?->failIfStale();

        $show = $run && ($run->isActive() || (
            in_array($run->status, [ImportRun::FAILED_VALIDATION, ImportRun::FAILED], true)
            && $run->updated_at->gt(now()->subHours(self::RECENT_HOURS))
        ));

        return $show ? response()->json($run->toStatusArray()) : response()->noContent();
    }
}
