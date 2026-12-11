<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\Migrations\GenericImportJob;
use App\Jobs\Migrations\MigrateLinkGalleryJob;
use App\Jobs\Migrations\MigrateWikiLinkingJob;
use App\Jobs\Migrations\MigrateWikiTermsLinkingJob;
use App\Models\Forum\ForumPost;
use App\Models\Forum\ForumThread;
use App\Models\Migration\MigrationAttribution;
use App\Models\Migration\MigrationIdMap;
use App\Models\Migration\MigrationLegacyUser;
use App\Models\Migration\MigrationLink;
use App\Models\Migration\MigrationLog;
use App\Models\Migration\MigrationMapping;
use App\Models\Migration\MigrationSource;
use App\Models\Tag\Taxonomy;
use App\Models\Tag\Term;
use App\Models\Ticket\Ticket;
use App\Models\User;
use App\Services\Migration\LinkAudit;
use App\Services\Migration\MigrationTargets;
use App\Services\Migration\RowMapper;
use App\Services\Migration\SourceQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class MigrationController extends Controller
{
    /**
     * How many link rows the report hands over. The numbers above the
     * table are counted in the database and stay complete; the rows
     * themselves are capped, because nobody reads the twenty-thousandth
     * one and sending it costs the same as the first.
     */
    public const LINK_PAGE = 2000;

    public const LINK_STATUSES = [
        MigrationLink::STATUS_PENDING,
        MigrationLink::STATUS_OK,
        MigrationLink::STATUS_BROKEN,
        MigrationLink::STATUS_UNSURE,
        MigrationLink::STATUS_SKIPPED,
    ];

    /**
     * Post-import steps: source-independent jobs that run over already
     * imported data. Row imports themselves are driven by the stored
     * mappings (Mappings tab) — see MigrationTargets.
     */
    protected array $migrations = [
        'linkGallery' => [
            'name'        => 'Link Gallery to Events',
            'description' => 'Attach gallery collections to imported events via the album name in the event details',
            'group'       => 'post',
            'job'         => MigrateLinkGalleryJob::class,
        ],
        'wikiLinking' => [
            'name'        => 'Wiki Internal Links',
            'description' => 'Rewrite remaining [[...]] links in imported wiki pages to real page links',
            'group'       => 'post',
            'job'         => MigrateWikiLinkingJob::class,
        ],
        'wikiTermsLinking' => [
            'name'        => 'Wiki Terms Linking',
            'description' => 'Rewrite remaining [[...]] links in wiki term descriptions',
            'group'       => 'post',
            'job'         => MigrateWikiTermsLinkingJob::class,
        ],
    ];

    public function __construct()
    {
        $this->middleware(['auth:sanctum']);
        $this->middleware(['permission.any:manage-migration']);
    }

    /**
     * Get list of available migrations.
     */
    public function index(): JsonResponse
    {
        $migrations = [];
        $order      = 0;
        foreach ($this->migrations as $key => $migration) {
            $migrations[] = [
                'key'         => $key,
                'name'        => $migration['name'],
                'description' => $migration['description'],
                'group'       => $migration['group'],
                // The steps build on each other: gallery links first, then
                // the wiki link rewrites (declaration order = run order).
                'order' => ++$order,
            ];
        }

        $activeBatches = $this->activeBatchIds();

        // Post-import steps only do something once rows were imported —
        // the UI warns when they are run on an empty site. "import_%" is
        // the key GenericImportJob logs mapping runs under (the "_" is a
        // single-character wildcard here, which no other key collides with).
        $importsRun = MigrationLog::where('migration_key', 'like', 'import_%')
            ->where('status', 'completed')
            ->exists();

        return response()->json([
            'migrations' => $migrations,
            'groups'     => [
                ['key' => 'post', 'name' => 'Post-import steps'],
            ],
            'activeBatches' => $activeBatches,
            'imports_run'   => $importsRun,
            // With the sync queue driver an import runs inside the request
            // that asked for it, which ties up a worker and can time out on a
            // big table. The screen says so rather than letting it look like
            // a hung import.
            'queue_sync' => config('queue.default') === 'sync',
            // How the link report stands, counted here so the guide can
            // say so without pulling the report itself across
            'links' => [
                'scanned' => MigrationLink::query()->exists(),
                'links'   => MigrationLink::query()->count(),
                'broken'  => MigrationLink::query()->broken()->count(),
            ],
        ]);
    }

    /**
     * Start migrations (dispatches jobs to queue).
     */
    /**
     * The batches that are pending or running, newest first.
     *
     * A run writes its log row before the job is handed over, so this answers
     * "what did I just start?" even while the starting request is still open —
     * which is how it is with the sync queue driver, where the import runs
     * inside that request.
     */
    private function activeBatchIds()
    {
        // Newest first: after a reload the screen should pick up the run that
        // is going on now, not whichever batch the database listed first.
        return MigrationLog::whereIn('status', ['pending', 'running'])
            ->groupBy('batch_id')
            ->orderByRaw('MAX(id) desc')
            ->pluck('batch_id');
    }

    public function active(): JsonResponse
    {
        return response()->json([
            'batches' => $this->activeBatchIds(),
        ]);
    }

    public function start(Request $request): JsonResponse
    {
        $request->validate([
            'migrations'   => 'required|array|min:1',
            'migrations.*' => 'string',
        ]);

        $requestedMigrations = $request->input('migrations');
        $batchId             = Str::uuid()->toString();

        // Validate all requested migrations exist
        foreach ($requestedMigrations as $key) {
            if ( ! array_key_exists($key, $this->migrations)) {
                return response()->json([
                    'error' => __('messages.migrations.unknown', ['key' => $key]),
                ], 400);
            }
        }

        // Create log entries and dispatch jobs
        foreach ($requestedMigrations as $index => $key) {
            $migration = $this->migrations[$key];

            // Create log entry
            $log = MigrationLog::create([
                'batch_id'       => $batchId,
                'migration_key'  => $key,
                'migration_name' => $migration['name'],
                'status'         => 'pending',
                'logs'           => [['type' => 'info', 'message' => __('messages.migrations.queued'), 'timestamp' => now()->toIso8601String()]],
            ]);

            // Dispatch job with delay to ensure sequential processing
            $jobClass = $migration['job'];
            $job      = new $jobClass($batchId, $log->id);

            // Add delay for sequential processing (each job starts 1 second after previous)
            dispatch($job)->delay(now()->addSeconds($index));
        }

        return response()->json([
            'message' => __('messages.migrations.queued_all'),
            'batchId' => $batchId,
            'count'   => count($requestedMigrations),
        ]);
    }

    /**
     * Get status of a batch.
     */
    public function status(string $batchId): JsonResponse
    {
        $logs = MigrationLog::where('batch_id', $batchId)
            ->orderBy('id')
            ->get();

        if ($logs->isEmpty()) {
            return response()->json(['error' => __('messages.migrations.batch_not_found')], 404);
        }

        $migrations = $logs->map(function ($log) {
            return [
                'key'         => $log->migration_key,
                'name'        => $log->migration_name,
                'status'      => $log->status,
                'total'       => $log->total_items,
                'processed'   => $log->processed_items,
                'errors'      => $log->error_count,
                'percentage'  => $log->getProgressPercentage(),
                'currentItem' => $log->current_item,
                'lastError'   => $log->last_error,
                'startedAt'   => $log->started_at?->toIso8601String(),
                'completedAt' => $log->completed_at?->toIso8601String(),
                // Every imported row writes to the log, so its last update is a
                // heartbeat: it tells a slow run apart from one whose process died.
                'updatedAt'   => $log->updated_at?->toIso8601String(),
            ];
        });

        // Calculate overall status
        $pending   = $logs->where('status', 'pending')->count();
        $running   = $logs->where('status', 'running')->count();
        $completed = $logs->where('status', 'completed')->count();
        $failed    = $logs->where('status', 'failed')->count();
        $total     = $logs->count();

        $overallStatus = 'pending';
        if ($running > 0) {
            $overallStatus = 'running';
        } elseif ($completed + $failed === $total) {
            $overallStatus = $failed > 0 ? 'completed_with_errors' : 'completed';
        }

        return response()->json([
            'batchId'      => $batchId,
            'status'       => $overallStatus,
            'lastUpdateAt' => $logs->max('updated_at')?->toIso8601String(),
            'summary'      => [
                'pending'   => $pending,
                'running'   => $running,
                'completed' => $completed,
                'failed'    => $failed,
                'total'     => $total,
            ],
            'migrations' => $migrations,
        ]);
    }

    /**
     * Get logs for a specific migration in a batch.
     */
    public function logs(string $batchId, string $migrationKey): JsonResponse
    {
        $log = MigrationLog::where('batch_id', $batchId)
            ->where('migration_key', $migrationKey)
            ->first();

        if ( ! $log) {
            return response()->json(['error' => __('messages.migrations.log_not_found')], 404);
        }

        return response()->json([
            'migration'  => $migrationKey,
            'name'       => $log->migration_name,
            'status'     => $log->status,
            'logs'       => $log->logs ?? [],
            'total'      => $log->total_items,
            'processed'  => $log->processed_items,
            'errors'     => $log->error_count,
            'percentage' => $log->getProgressPercentage(),
        ]);
    }

    /**
     * Cancel a batch: pending migrations are skipped by their queued jobs,
     * and running ones notice the status change and stop (they poll it
     * between items via BaseMigrationJob::checkForCancellation()).
     */
    public function cancel(string $batchId): JsonResponse
    {
        $updated = MigrationLog::where('batch_id', $batchId)
            ->whereIn('status', ['pending', 'running'])
            ->update([
                'status'       => 'failed',
                'last_error'   => __('messages.migrations.cancelled'),
                'completed_at' => now(),
            ]);

        return response()->json([
            'message'   => __('messages.migrations.cancelled_count', ['count' => $updated]),
            'cancelled' => $updated,
        ]);
    }

    /**
     * Get recent batches.
     */
    public function history(): JsonResponse
    {
        $batches = MigrationLog::selectRaw('
                batch_id,
                MIN(created_at) as started_at,
                MAX(completed_at) as completed_at,
                COUNT(*) as total_migrations,
                SUM(CASE WHEN status = "completed" THEN 1 ELSE 0 END) as completed,
                SUM(CASE WHEN status = "failed" THEN 1 ELSE 0 END) as failed
            ')
            ->groupBy('batch_id')
            ->orderByDesc('started_at')
            ->limit(20)
            ->get();

        // What actually ran, so the list can say more than "1 migrations".
        // One query for every batch on the page, in the order they were logged.
        $names = MigrationLog::whereIn('batch_id', $batches->pluck('batch_id'))
            ->orderBy('id')
            ->get(['batch_id', 'migration_name'])
            ->groupBy('batch_id');

        return response()->json([
            'batches' => $batches->map(function ($batch) use ($names) {
                // MySQL returns COUNT() as an int but SUM() as a string, so the
                // strict comparison that used to sit here was never true and
                // every finished batch was reported as still running.
                $total     = (int) $batch->total_migrations;
                $completed = (int) $batch->completed;
                $failed    = (int) $batch->failed;

                return [
                    'batchId'         => $batch->batch_id,
                    'startedAt'       => $batch->started_at,
                    'completedAt'     => $batch->completed_at,
                    'totalMigrations' => $total,
                    'completed'       => $completed,
                    'failed'          => $failed,
                    'names'           => ($names->get($batch->batch_id) ?? collect())->pluck('migration_name')->all(),
                    'status'          => $failed > 0
                        ? 'completed_with_errors'
                        : ($completed === $total ? 'completed' : 'running'),
                ];
            }),
        ]);
    }

    /**
     * Clear old migration logs.
     */
    public function clearHistory(): JsonResponse
    {
        $deleted = MigrationLog::where('created_at', '<', now()->subDays(7))->delete();

        return response()->json([
            'message' => __('messages.migrations.deleted_count', ['count' => $deleted]),
            'deleted' => $deleted,
        ]);
    }

    public function sources(): JsonResponse
    {
        return response()->json(
            MigrationSource::withCount('mappings')->orderBy('name')->get()
        );
    }

    public function storeSource(Request $request): JsonResponse
    {
        $source = MigrationSource::create($request->validate($this->sourceRules()));

        return response()->json($source, 201);
    }

    public function updateSource(Request $request, MigrationSource $source): JsonResponse
    {
        $data = $request->validate($this->sourceRules(false));

        // An empty password field means "keep the stored one".
        if (($data['password'] ?? '') === '' || $data['password'] === null) {
            unset($data['password']);
        }

        $source->update($data);

        return response()->json($source);
    }

    public function deleteSource(MigrationSource $source): JsonResponse
    {
        $source->delete();

        return response()->json(['message' => 'Source deleted']);
    }

    public function testSource(MigrationSource $source): JsonResponse
    {
        try {
            $tables = $this->tableNames($source);

            return response()->json([
                'ok'     => true,
                'tables' => count($tables),
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'ok'    => false,
                'error' => $e->getMessage(),
            ], 422);
        }
    }

    public function sourceTables(MigrationSource $source): JsonResponse
    {
        try {
            return response()->json(['tables' => $this->tableNames($source)]);
        } catch (\Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
    }

    public function sourceColumns(MigrationSource $source, string $table): JsonResponse
    {
        try {
            // The table name ends up in identifier position — only accept
            // names that actually exist in the source schema.
            if ( ! in_array($table, $this->tableNames($source), true)) {
                return response()->json(['error' => 'Unknown table'], 404);
            }

            $connection = $source->connectionName();
            $columns    = collect(Schema::connection($connection)->getColumns($table))
                ->map(fn ($column) => [
                    'name' => $column['name'],
                    'type' => $column['type_name'] ?? $column['type'] ?? null,
                ])
                ->values();

            $sample = (array) DB::connection($connection)->table($table)->first();

            return response()->json([
                'columns'  => $columns,
                'sample'   => $sample,
                'rowCount' => DB::connection($connection)->table($table)->count(),
            ]);
        } catch (\Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
    }

    public function targets(): JsonResponse
    {
        return response()->json([
            'targets' => collect(MigrationTargets::all())
                ->map(fn ($target, $key) => ['key' => $key] + $target)
                ->values(),
            'transforms' => RowMapper::TRANSFORMS,
        ]);
    }

    public function mappings(): JsonResponse
    {
        $mappings = MigrationMapping::with('source:id,name,driver')->orderBy('name')->get();

        // Newest run per mapping in a single grouped query — the listing
        // shows "last run" for every mapping, so a per-mapping lookup would
        // be an N+1.
        $keys     = $mappings->map(fn ($mapping) => GenericImportJob::migrationKeyFor($mapping->id))->all();
        $lastRuns = MigrationLog::whereIn('id', function ($query) use ($keys) {
            $query->from('migration_logs')
                ->selectRaw('MAX(id)')
                ->whereIn('migration_key', $keys)
                ->groupBy('migration_key');
        })->get()->keyBy('migration_key');

        return response()->json(
            $mappings->map(function (MigrationMapping $mapping) use ($lastRuns) {
                $log = $lastRuns->get(GenericImportJob::migrationKeyFor($mapping->id));

                return $mapping->toArray() + [
                    'last_run' => $log ? [
                        'status'          => $log->status,
                        'total_items'     => $log->total_items,
                        'processed_items' => $log->processed_items,
                        'error_count'     => $log->error_count,
                        'started_at'      => $log->started_at?->toIso8601String(),
                        'completed_at'    => $log->completed_at?->toIso8601String(),
                        // Heartbeat. Without it the row chip cannot tell a slow
                        // import from one whose process died, and says "running"
                        // for a run that stopped hours ago.
                        'updated_at'      => $log->updated_at?->toIso8601String(),
                        'batch_id'        => $log->batch_id,
                    ] : null,
                ];
            })->values()
        );
    }

    public function storeMapping(Request $request): JsonResponse
    {
        $mapping = MigrationMapping::create($request->validate($this->mappingRules()));

        return response()->json($mapping->load('source:id,name,driver'), 201);
    }

    public function updateMapping(Request $request, MigrationMapping $mapping): JsonResponse
    {
        $mapping->update($request->validate($this->mappingRules(false)));

        return response()->json($mapping->load('source:id,name,driver'));
    }

    public function deleteMapping(MigrationMapping $mapping): JsonResponse
    {
        $mapping->delete();

        return response()->json(['message' => 'Mapping deleted']);
    }

    /**
     * Export all mappings as portable JSON (sources referenced by name).
     */
    public function exportMappings(): JsonResponse
    {
        $mappings = MigrationMapping::with('source:id,name')->orderBy('name')->get();

        return response()->json([
            'mappings' => $mappings->map(fn ($mapping) => array_filter([
                'source'       => $mapping->source?->name,
                'name'         => $mapping->name,
                'target'       => $mapping->target,
                'source_table' => $mapping->source_table,
                'field_map'    => $mapping->field_map,
                'options'      => $mapping->options,
            ], fn ($value) => $value !== null)),
        ]);
    }

    /**
     * Import mappings from the JSON produced by exportMappings (or written
     * by hand). Sources are referenced by name; a mapping whose name already
     * exists is updated, so imports are idempotent.
     */
    public function importMappings(Request $request): JsonResponse
    {
        $request->validate([
            'mappings'          => 'required|array|min:1',
            'mappings.*'        => 'array',
            'mappings.*.source' => 'nullable|string|max:255',
        ]);

        $created = 0;
        $updated = 0;
        $errors  = [];

        foreach ($request->input('mappings') as $index => $item) {
            $label = is_array($item) ? ($item['name'] ?? "#{$index}") : "#{$index}";

            // Resolve the source by name unless an id is given directly.
            if (empty($item['migration_source_id']) && ! empty($item['source'])) {
                $source = MigrationSource::where('name', $item['source'])->first();
                if ( ! $source) {
                    $errors[] = "{$label}: unknown source \"{$item['source']}\" — create it on the Sources tab first";

                    continue;
                }
                $item['migration_source_id'] = $source->id;
            }
            unset($item['source']);

            $validator = Validator::make($item, $this->mappingRules());
            if ($validator->fails()) {
                $errors[] = "{$label}: " . implode(' ', $validator->errors()->all());

                continue;
            }
            $data = $validator->validated();

            $existing = MigrationMapping::where('name', $data['name'])->first();
            if ($existing) {
                $existing->update($data);
                $updated++;
            } else {
                MigrationMapping::create($data);
                $created++;
            }
        }

        $failedCompletely = $errors && $created === 0 && $updated === 0;

        return response()->json([
            'created' => $created,
            'updated' => $updated,
            'errors'  => $errors,
        ], $failedCompletely ? 422 : 200);
    }

    /**
     * Dry run: map the first rows of the source table without writing
     * anything, and report validation problems per row.
     */
    public function previewMapping(MigrationMapping $mapping): JsonResponse
    {
        try {
            $available = $this->tableNames($mapping->source);
            foreach (SourceQuery::tables($mapping) as $table) {
                if ( ! in_array($table, $available, true)) {
                    return response()->json(['error' => "Source table \"{$table}\" no longer exists"], 422);
                }
            }

            $mapper = new RowMapper($mapping->field_map);
            $query  = SourceQuery::build($mapping);

            $rows    = (clone $query)->limit(10)->get();
            $preview = $rows->map(function ($row) use ($mapper, $mapping) {
                $mapped = $mapper->map((array) $row);

                return [
                    'mapped' => $mapped,
                    'errors' => MigrationTargets::validateRow($mapping->target, $mapped),
                ];
            });

            return response()->json([
                'total' => (clone $query)->count(),
                'rows'  => $preview,
            ]);
        } catch (\Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
    }

    /**
     * Queue an import run for a mapping; reuses the batch status/log
     * endpoints the dashboard already polls.
     */
    public function runMapping(MigrationMapping $mapping): JsonResponse
    {
        $batchId = Str::uuid()->toString();

        $log = MigrationLog::create([
            'batch_id'       => $batchId,
            'migration_key'  => GenericImportJob::migrationKeyFor($mapping->id),
            'migration_name' => $mapping->name,
            'status'         => 'pending',
            'logs'           => [['type' => 'info', 'message' => __('messages.migrations.queued'), 'timestamp' => now()->toIso8601String()]],
        ]);

        dispatch(new GenericImportJob($batchId, $log->id, $mapping->id));

        return response()->json([
            'message' => __('messages.migrations.queued_all'),
            'batchId' => $batchId,
            'count'   => 1,
        ]);
    }

    // ------------------------------------------------------------------
    // Link report: what the imported content points at, and whether any
    // of it is still there (LinkAudit). Scanning is a database walk and
    // runs in one request; checking asks other people's servers, so it
    // is handed out in batches the browser works through.
    // ------------------------------------------------------------------

    public function links(Request $request, LinkAudit $audit): JsonResponse
    {
        $validated = $request->validate([
            'scope'  => ['nullable', 'string', Rule::in([MigrationLink::SCOPE_INTERNAL, MigrationLink::SCOPE_LEGACY, MigrationLink::SCOPE_EXTERNAL])],
            'status' => ['nullable', 'string', Rule::in(self::LINK_STATUSES)],
            'host'   => ['nullable', 'string', 'max:255'],
            'search' => ['nullable', 'string', 'max:255'],
        ]);

        $query = MigrationLink::query()
            ->when($validated['scope'] ?? null, fn ($q, $scope) => $q->where('scope', $scope))
            ->when($validated['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when($validated['host'] ?? null, fn ($q, $host) => $q->where('host', $host))
            ->when($validated['search'] ?? null, fn ($q, $search) => $q->where('url', 'like', '%' . $search . '%'));

        $matching = (clone $query)->count();

        $links = $query
            // Worst first: a report is read from the top, and what is
            // broken and used everywhere belongs there
            ->orderByRaw(sprintf(
                "case status when '%s' then 0 when '%s' then 1 when '%s' then 2 else 3 end",
                MigrationLink::STATUS_BROKEN,
                MigrationLink::STATUS_UNSURE,
                MigrationLink::STATUS_PENDING
            ))
            ->orderByDesc('occurrence_count')
            ->orderBy('id')
            ->limit(self::LINK_PAGE)
            ->get()
            ->map(fn (MigrationLink $link) => [
                'id'           => $link->id,
                'url'          => $link->url,
                'host'         => $link->host,
                'scope'        => $link->scope,
                'kind'         => $link->kind,
                'status'       => $link->status,
                'http_status'  => $link->http_status,
                'redirect_url' => $link->redirect_url,
                'reason'       => $link->reason,
                'uses'         => $link->occurrence_count,
                'occurrences'  => $link->occurrences ?: [],
                'checked_at'   => $link->checked_at?->toIso8601String(),
            ]);

        return response()->json([
            'links'    => $links,
            'matching' => $matching,
            // The table is capped; the numbers never are
            'limit'        => self::LINK_PAGE,
            'summary'      => $audit->summary(),
            'hosts'        => $audit->hosts(),
            'legacy_hosts' => $audit->legacyHosts(),
            'places'       => collect($audit->places())->map(fn ($place, $key) => [
                'key'   => $key,
                'label' => $place['label'],
            ])->values(),
        ]);
    }

    /**
     * Read the content again and write down every link in it.
     */
    public function scanLinks(Request $request, LinkAudit $audit): JsonResponse
    {
        $validated = $request->validate([
            'legacy_hosts'   => ['nullable', 'array'],
            'legacy_hosts.*' => ['nullable', 'string', 'max:255'],
        ]);

        // Saved before the scan, because it is what decides whether a
        // link counts as pointing at the old site or at the wider web
        if (array_key_exists('legacy_hosts', $validated)) {
            $audit->setLegacyHosts($validated['legacy_hosts'] ?? []);
        }

        $result = $audit->scan();

        return response()->json([
            'message' => __('messages.migrations.links_scanned', [
                'links'   => $result['links'],
                'records' => $result['records'],
            ]),
            'result'       => $result,
            'summary'      => $audit->summary(),
            'legacy_hosts' => $audit->legacyHosts(),
        ]);
    }

    /**
     * Ask about one batch of links.
     *
     * The browser calls this until nothing is left, which is what keeps
     * a report over a few thousand links inside request timeouts the
     * same way the big imports stay out of them.
     */
    public function checkLinks(Request $request, LinkAudit $audit): JsonResponse
    {
        $validated = $request->validate([
            'limit'    => ['nullable', 'integer', 'min:1', 'max:50'],
            'scopes'   => ['nullable', 'array'],
            'scopes.*' => ['string', Rule::in([MigrationLink::SCOPE_INTERNAL, MigrationLink::SCOPE_LEGACY, MigrationLink::SCOPE_EXTERNAL])],
            // Only ever sent on the first call of a run: it puts the
            // verdicts back to pending, and sending it on every call
            // would keep the browser checking the same links forever
            'reset' => ['nullable', 'boolean'],
        ]);

        $scopes = $validated['scopes'] ?? LinkAudit::CHECKED_SCOPES;
        $reset  = 0;

        if ($validated['reset'] ?? false) {
            $reset = $audit->reset($scopes);
        }

        $result = $audit->check($scopes, (int) ($validated['limit'] ?? 10));

        return response()->json([
            'result'  => $result + ['reset' => $reset],
            'summary' => $audit->summary(),
        ]);
    }

    public function clearLinks(): JsonResponse
    {
        $removed = MigrationLink::query()->delete();

        return response()->json([
            'message' => __('messages.migrations.links_cleared', ['count' => $removed]),
        ]);
    }

    // ------------------------------------------------------------------
    // Legacy users: imported records remember their old owner's username
    // (migration_attributions); once the person registers, an admin
    // assigns the legacy identity and the content moves to their account.
    // ------------------------------------------------------------------

    public function legacyUsers(): JsonResponse
    {
        // Identity is (legacy system, username) — "Vimes" in the wiki and
        // "Vimes" in the forum may be different people.
        $rows = MigrationAttribution::query()
            ->selectRaw('legacy_source, legacy_username, attributable_type, COUNT(*) as items, MAX(assigned_user_id) as assigned_user_id, MAX(assigned_at) as assigned_at')
            ->groupBy('legacy_source', 'legacy_username', 'attributable_type')
            ->get()
            ->groupBy(fn ($row) => $row->legacy_source . '|' . $row->legacy_username);

        $assignedUsers = User::whereIn(
            'id',
            $rows->flatten()->pluck('assigned_user_id')->filter()->unique()
        )->get(['id', 'username'])->keyBy('id');

        // Open claim tickets for legacy accounts.
        $claims = Ticket::whereHas('ticketType', fn ($q) => $q->where('slug', 'legacy-account-claim'))
            ->whereIn('status', ['open', 'in_progress', 'pending'])
            ->with('creator:id,username,email')
            ->get();

        // Directory entries imported via the "Legacy Users" target: full
        // roster with e-mails, keyed like the attribution groups.
        $directory = MigrationLegacyUser::with('assignedUser:id,username')->get()
            ->keyBy(fn ($entry) => $entry->legacy_source . '|' . $entry->username);

        // Registered users matching a directory e-mail → suggestions.
        $registeredByEmail = User::whereIn(
            'email',
            $directory->pluck('email')->filter()->unique()
        )->get(['id', 'username', 'email'])->keyBy(fn ($user) => mb_strtolower($user->email));

        $legacyUsers = $rows->map(function ($types) use ($assignedUsers, $claims, $directory, $registeredByEmail) {
            $legacySource   = $types->first()->legacy_source;
            $legacyUsername = $types->first()->legacy_username;
            $assignedId     = $types->pluck('assigned_user_id')->filter()->first();
            $entry          = $directory->get($legacySource . '|' . $legacyUsername);
            $suggested      = $entry?->email ? $registeredByEmail->get(mb_strtolower($entry->email)) : null;
            $claim          = $this->matchClaim($claims, $legacySource, $legacyUsername, $entry);

            return [
                'legacy_source'   => $legacySource,
                'legacy_username' => $legacyUsername,
                'email'           => $entry?->email,
                'legacy_user_id'  => $entry?->legacy_user_id,
                'items'           => $types->sum('items'),
                'types'           => $types->mapWithKeys(fn ($row) => [class_basename($row->attributable_type) => (int) $row->items]),
                'assigned_user'   => $assignedId ? $assignedUsers->get($assignedId)?->only(['id', 'username']) : ($entry?->assignedUser?->only(['id', 'username'])),
                'assigned_at'     => $types->pluck('assigned_at')->filter()->first(),
                'suggested_user'  => $suggested?->only(['id', 'username']),
                'claim'           => $this->claimPayload($claim, $entry),
            ];
        });

        // Directory entries without any imported content still belong on
        // the roster (0 items).
        $covered = $legacyUsers->map(fn ($row) => $row['legacy_source'] . '|' . $row['legacy_username']);
        // toBase(): Eloquent\Collection::except() filters by model primary
        // keys, not the (source|username) collection keys used here.
        $directoryOnly = $directory->toBase()->except($covered->all())->map(function ($entry) use ($registeredByEmail, $claims) {
            $suggested = $entry->email ? $registeredByEmail->get(mb_strtolower($entry->email)) : null;
            $claim     = $this->matchClaim($claims, $entry->legacy_source, $entry->username, $entry);

            return [
                'legacy_source'   => $entry->legacy_source,
                'legacy_username' => $entry->username,
                'email'           => $entry->email,
                'legacy_user_id'  => $entry->legacy_user_id,
                'items'           => 0,
                'types'           => (object) [],
                'assigned_user'   => $entry->assignedUser?->only(['id', 'username']),
                'assigned_at'     => $entry->assigned_user_id ? $entry->updated_at : null,
                'suggested_user'  => $suggested?->only(['id', 'username']),
                'claim'           => $this->claimPayload($claim, $entry),
            ];
        })->values();

        $legacyUsers = $legacyUsers->concat($directoryOnly)->sortBy([
            fn ($a, $b) => strnatcasecmp($a['legacy_username'], $b['legacy_username'])
                ?: strnatcasecmp($a['legacy_source'], $b['legacy_source']),
        ])->values();

        return response()->json(['legacyUsers' => $legacyUsers]);
    }

    /**
     * Assign a legacy username to a registered user: every attributed
     * record's ownership moves to that user, and an open claim ticket for
     * it is resolved.
     */
    public function assignLegacyUser(Request $request): JsonResponse
    {
        $data = $request->validate([
            'legacy_username' => 'required|string|max:255',
            'legacy_source'   => 'required|string|max:255',
            'user'            => 'required|string|max:255',
        ]);

        $user = User::where('username', $data['user'])
            ->orWhere('email', $data['user'])
            ->first();
        if ( ! $user) {
            return response()->json(['message' => __('messages.migrations.user_not_found', ['user' => $data['user']])], 422);
        }

        // Scoped to one legacy system: assigning "Vimes" from the wiki must
        // not touch a "Vimes" imported from another system.
        $attributions = MigrationAttribution::where('legacy_username', $data['legacy_username'])
            ->where('legacy_source', $data['legacy_source'])
            ->get();
        $directoryEntry = MigrationLegacyUser::where('legacy_source', $data['legacy_source'])
            ->where('username', $data['legacy_username'])
            ->first();
        if ($attributions->isEmpty() && ! $directoryEntry) {
            return response()->json(['message' => __('messages.migrations.legacy_user_not_found', ['name' => $data['legacy_username']])], 404);
        }

        $reassigned = [];

        DB::transaction(function () use ($attributions, $directoryEntry, $user, $data, &$reassigned) {
            foreach ($attributions->groupBy('attributable_type') as $type => $group) {
                $ids = $group->pluck('attributable_id')->all();

                if ($type === Media::class) {
                    // Media has no user_id column — record the owner as a
                    // custom property instead.
                    foreach ($type::whereIn('id', $ids)->cursor() as $media) {
                        $media->setCustomProperty('user_id', $user->id);
                        $media->save();
                    }
                } else {
                    $model = new $type;
                    $type::whereIn($model->getKeyName(), $ids)->update(['user_id' => $user->id]);

                    // Forum content displayed the legacy author's name as a
                    // placeholder — the real account takes over now.
                    if (in_array($type, [ForumThread::class, ForumPost::class], true)) {
                        foreach ($type::whereIn($model->getKeyName(), $ids)->whereNotNull('meta')->cursor() as $record) {
                            $meta = $record->meta;
                            unset($meta['legacy_author']);
                            $record->meta = $meta ?: null;
                            $record->saveQuietly();
                        }
                    }
                }

                $reassigned[class_basename($type)] = count($ids);
            }

            MigrationAttribution::where('legacy_username', $data['legacy_username'])
                ->where('legacy_source', $data['legacy_source'])
                ->update(['assigned_user_id' => $user->id, 'assigned_at' => now()]);

            $directoryEntry?->update(['assigned_user_id' => $user->id]);

            // Resolve a matching claim ticket once nothing remains
            // unassigned for the claimed username.
            $stillUnassigned = MigrationAttribution::where('legacy_username', $data['legacy_username'])
                ->whereNull('assigned_user_id')
                ->exists();
            if ( ! $stillUnassigned) {
                Ticket::whereHas('ticketType', fn ($q) => $q->where('slug', 'legacy-account-claim'))
                    ->whereIn('status', ['open', 'in_progress', 'pending'])
                    ->get()
                    ->filter(fn ($ticket) => mb_strtolower($ticket->metadata['legacy_username'] ?? '') === mb_strtolower($data['legacy_username']))
                    ->each(fn ($ticket) => $ticket->update(['status' => 'resolved', 'resolved_at' => now()]));
            }
        });

        return response()->json([
            'message'    => __('messages.migrations.legacy_assigned', ['name' => $data['legacy_username'], 'user' => $user->username]),
            'reassigned' => $reassigned,
        ]);
    }

    /**
     * Remove legacy identities from the roster.
     *
     * Old sites arrive with their whole user table, spam registrations and
     * bots included, and most of those never wrote anything. Imported content
     * is never deleted here. An identity that is credited with content keeps
     * it: dropping the attribution rows would cut that content loose from its
     * old author and make it unassignable, so it is skipped unless the caller
     * asks for it explicitly.
     */
    public function deleteLegacyUsers(Request $request): JsonResponse
    {
        $data = $request->validate([
            'users'                   => 'required|array|min:1|max:5000',
            'users.*.legacy_source'   => 'required|string|max:255',
            'users.*.legacy_username' => 'required|string|max:255',
            'with_content'            => 'sometimes|boolean',
        ]);

        $withContent  = (bool) ($data['with_content'] ?? false);
        $removed      = 0;
        $entries      = 0;
        $attributions = 0;
        $skipped      = [];

        DB::transaction(function () use ($data, $withContent, &$removed, &$entries, &$attributions, &$skipped) {
            foreach ($data['users'] as $identity) {
                $source   = $identity['legacy_source'];
                $username = $identity['legacy_username'];

                $credited = MigrationAttribution::where('legacy_source', $source)
                    ->where('legacy_username', $username);

                $owned = (clone $credited)->count();

                if ($owned > 0 && ! $withContent) {
                    $skipped[] = $username;

                    continue;
                }

                if ($owned > 0) {
                    $attributions += $credited->delete();
                }

                $entries += MigrationLegacyUser::where('legacy_source', $source)
                    ->where('username', $username)
                    ->delete();

                $removed++;
            }
        });

        return response()->json([
            'removed'              => $removed,
            'entries_deleted'      => $entries,
            'attributions_deleted' => $attributions,
            'skipped'              => $skipped,
        ]);
    }

    /**
     * Move the imported forum into an archive category chosen by the
     * admin: top-level imported categories are re-parented under it
     * (internal hierarchy preserved), and imported threads can be locked.
     */
    public function archiveForumImport(Request $request): JsonResponse
    {
        $data = $request->validate([
            'category'     => 'required|string|max:255',
            'lock_threads' => 'nullable|boolean',
        ]);

        // Everything the forum import created, via the id maps.
        $categoryIds = MigrationIdMap::where('context', 'forum_category')
            ->where('mappable_type', Taxonomy::class)
            ->pluck('mappable_id');
        $threadIds = MigrationIdMap::where('context', 'forum_topic')
            ->where('mappable_type', ForumThread::class)
            ->pluck('mappable_id');

        // Categories created implicitly by thread imports (no category
        // mapping) count too.
        $threadCategoryIds = ForumThread::whereIn('id', $threadIds)->distinct()->pluck('taxonomy_id');
        $allCategoryIds    = $categoryIds->concat($threadCategoryIds)->unique()->values();

        if ($allCategoryIds->isEmpty()) {
            return response()->json(['message' => __('messages.migrations.forum_archive_nothing')], 404);
        }

        $archiveTerm = Term::firstOrCreateByTitle(trim($data['category']));
        $archive     = Taxonomy::firstOrCreate(
            ['term_id' => $archiveTerm->id, 'taxonomy' => 'forum_cat'],
            ['sort' => 0, 'visible' => true, 'searchable' => true, 'properties' => []]
        );

        $moved  = 0;
        $locked = 0;

        DB::transaction(function () use ($allCategoryIds, $archive, $threadIds, $data, &$moved, &$locked) {
            $categories = Taxonomy::whereIn('id', $allCategoryIds)
                ->where('id', '!=', $archive->id)
                ->get();
            $idSet = $categories->pluck('id')->all();

            foreach ($categories as $category) {
                // Keep the internal hierarchy: only top-level imported
                // categories (parent not imported itself) move under the
                // archive.
                $parentIsImported = $category->parent_id && in_array($category->parent_id, $idSet, true);
                if ( ! $parentIsImported && $category->parent_id !== $archive->id) {
                    $category->parent_id = $archive->id;
                    $category->save();
                    $moved++;
                }
            }

            if ($data['lock_threads'] ?? false) {
                $locked = ForumThread::whereIn('id', $threadIds)
                    ->where('is_locked', false)
                    ->update(['is_locked' => true]);
            }
        });

        return response()->json([
            'message'          => __('messages.migrations.forum_archived', ['category' => $archiveTerm->title]),
            'moved_categories' => $moved,
            'locked_threads'   => $locked,
        ]);
    }

    // ------------------------------------------------------------------
    // Generic migration tool: sources, schema introspection, mappings
    // ------------------------------------------------------------------

    private function sourceRules(bool $creating = true): array
    {
        return [
            'name'     => ($creating ? 'required' : 'sometimes') . '|string|max:255',
            'driver'   => [$creating ? 'required' : 'sometimes', Rule::in(MigrationSource::DRIVERS)],
            'host'     => 'nullable|string|max:255',
            'port'     => 'nullable|integer|min:1|max:65535',
            'database' => ($creating ? 'required' : 'sometimes') . '|string|max:1024',
            'username' => 'nullable|string|max:255',
            'password' => 'nullable|string|max:1024',
            'charset'  => 'nullable|string|max:64',
        ];
    }

    private function mappingRules(bool $creating = true): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'migration_source_id'        => [$required, 'integer', Rule::exists('migration_sources', 'id')],
            'name'                       => "{$required}|string|max:255",
            'target'                     => [$required, Rule::in(array_keys(MigrationTargets::all()))],
            'source_table'               => "{$required}|string|max:255",
            'field_map'                  => "{$required}|array",
            'field_map.*'                => 'array',
            'field_map.*.source'         => 'nullable|string|max:255',
            'field_map.*.transform'      => ['nullable', Rule::in(RowMapper::TRANSFORMS)],
            'field_map.*.format'         => 'nullable|string|max:64',
            'field_map.*.template'       => 'nullable|string|max:1024',
            // Without this the validator drops default-only fields: validated()
            // returns just the keys it knows, so a spec like
            // {"legacy_source": {"default": "wiki"}} was saved as an empty
            // field and every imported row then failed its required check.
            'field_map.*.default'        => 'nullable',
            'options'                    => 'nullable|array',
            'options.locale'             => 'nullable|string|max:10|regex:/^[a-z]{2}(-[A-Za-z]{2,4})?$/',
            'options.joins'              => 'nullable|array',
            'options.joins.*'            => 'array',
            'options.joins.*.table'      => 'required|string|max:255|regex:/^[A-Za-z0-9_]+$/',
            'options.joins.*.type'       => ['nullable', Rule::in(SourceQuery::JOIN_TYPES)],
            'options.joins.*.first'      => ['required', 'string', 'max:255', 'regex:' . SourceQuery::IDENTIFIER_PATTERN],
            'options.joins.*.operator'   => ['nullable', Rule::in(SourceQuery::OPERATORS)],
            'options.joins.*.second'     => ['required', 'string', 'max:255', 'regex:' . SourceQuery::IDENTIFIER_PATTERN],
            'options.wheres'             => 'nullable|array',
            'options.wheres.*'           => 'array',
            'options.wheres.*.column'    => ['required', 'string', 'max:255', 'regex:' . SourceQuery::IDENTIFIER_PATTERN],
            'options.wheres.*.operator'  => ['nullable', Rule::in(SourceQuery::OPERATORS)],
            'options.wheres.*.value'     => 'nullable|string|max:1024',
            'options.wheres.*.compare'   => ['nullable', Rule::in(['value', 'column'])],
            'options.order_by'           => 'nullable|array',
            'options.order_by.column'    => ['required_with:options.order_by', 'string', 'max:255', 'regex:' . SourceQuery::IDENTIFIER_PATTERN],
            'options.order_by.direction' => ['nullable', Rule::in(['asc', 'desc'])],
        ];
    }

    /**
     * A claim matches an identity by claimed username — or, when the
     * claimant provided the old e-mail / member id, by those matching the
     * directory entry (covers misremembered usernames).
     */
    private function matchClaim($claims, string $legacySource, string $legacyUsername, ?MigrationLegacyUser $entry): ?Ticket
    {
        return $claims->first(function ($ticket) use ($legacySource, $legacyUsername, $entry) {
            $meta        = $ticket->metadata ?? [];
            $claimSource = $meta['legacy_source'] ?? null;
            if ($claimSource !== null && $claimSource !== $legacySource) {
                return false;
            }

            if (mb_strtolower($meta['legacy_username'] ?? '') === mb_strtolower($legacyUsername)) {
                return true;
            }

            if ($entry?->email && ! empty($meta['legacy_email'])
                && mb_strtolower($meta['legacy_email']) === mb_strtolower($entry->email)) {
                return true;
            }

            return $entry?->legacy_user_id && ! empty($meta['legacy_user_id'])
                && (string) $meta['legacy_user_id'] === (string) $entry->legacy_user_id;
        });
    }

    /**
     * Claim info for the listing, incl. how well the provided proof
     * matches the legacy-user directory.
     */
    private function claimPayload(?Ticket $claim, ?MigrationLegacyUser $entry): ?array
    {
        if ( ! $claim) {
            return null;
        }

        $meta       = $claim->metadata ?? [];
        $claimEmail = $meta['legacy_email'] ?? null;

        return [
            'ticket_id'      => $claim->id,
            'user'           => $claim->creator?->only(['id', 'username']),
            'legacy_email'   => $claimEmail,
            'legacy_user_id' => $meta['legacy_user_id'] ?? null,
            // The claimant's registered e-mail OR the provided legacy e-mail
            // matches the directory entry.
            'email_verified' => (bool) ($entry?->email && (
                ($claim->creator && mb_strtolower($claim->creator->email) === mb_strtolower($entry->email))
                || ($claimEmail && mb_strtolower($claimEmail) === mb_strtolower($entry->email))
            )),
            // The provided member id matches the directory entry.
            'id_verified' => (bool) ($entry?->legacy_user_id && ! empty($meta['legacy_user_id'])
                && (string) $meta['legacy_user_id'] === (string) $entry->legacy_user_id),
        ];
    }

    /**
     * @return string[]
     */
    private function tableNames(MigrationSource $source): array
    {
        $connection = $source->connectionName();

        return collect(Schema::connection($connection)->getTables())
            ->filter(function ($table) use ($source) {
                // On MySQL/MariaDB getTables() lists every schema the DB user
                // can see — including this app's own tables. Only tables of
                // the configured source database are usable (they are queried
                // unqualified), so hide the rest.
                if ( ! in_array($source->driver, ['mysql', 'mariadb'], true)) {
                    return true;
                }

                $schema = is_array($table) ? ($table['schema'] ?? null) : ($table->schema ?? null);

                return $schema === null || $schema === $source->database;
            })
            ->map(fn ($table) => is_array($table) ? $table['name'] : $table->name)
            ->values()
            ->all();
    }
}
