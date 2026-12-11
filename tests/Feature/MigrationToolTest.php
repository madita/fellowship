<?php

namespace Tests\Feature;

use App\Jobs\Migrations\GenericImportJob;
use App\Jobs\Migrations\MigrateLinkGalleryJob;
use App\Models\Collection;
use App\Models\Event\Event;
use App\Models\Event\EventType;
use App\Models\Migration\MigrationAttribution;
use App\Models\Migration\MigrationLegacyUser;
use App\Models\Migration\MigrationLog;
use App\Models\Migration\MigrationMapping;
use App\Models\Migration\MigrationSource;
use App\Models\Page;
use App\Models\User;
use App\Models\Wiki;
use Illuminate\Support\Str;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PDO;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * End-to-end test of the generic migration tool against a real (temporary
 * sqlite) source database: source CRUD + introspection, mapping with
 * transforms, dry-run preview and an actual import run (sync queue).
 */
class MigrationToolTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;
    protected string $sourceDbPath;

    protected function setUp(): void
    {
        parent::setUp();

        Role::create(['name' => 'admin', 'guard_name' => 'api', 'display_name' => 'Admin']);
        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');

        // Import targets default to user_id 1 / event_type_id 1.
        EventType::create(['name' => 'Imported', 'color' => '#000000', 'options' => '{}']);

        // Build a legacy-style source database.
        $this->sourceDbPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'migration_source_' . uniqid() . '.sqlite';
        $pdo = new PDO('sqlite:' . $this->sourceDbPath);
        $pdo->exec('CREATE TABLE treffen (location TEXT, bericht TEXT, starttag TEXT, startzeit TEXT, x REAL, y REAL, foto_topic TEXT)');
        $pdo->exec("INSERT INTO treffen VALUES ('Town Hall &amp; Garden', 'First meetup', '20240315', '1830', 52.5, 13.4, 'Hanau Juni 2004')");
        $pdo->exec("INSERT INTO treffen VALUES ('Old Docks', 'Second meetup', '20240401', '1900', NULL, NULL, NULL)");
        $pdo->exec("INSERT INTO treffen VALUES ('Broken Row', 'No date at all', NULL, NULL, NULL, NULL, NULL)");
        unset($pdo);
    }

    protected function tearDown(): void
    {
        @unlink($this->sourceDbPath);
        parent::tearDown();
    }

    private function createSource(): MigrationSource
    {
        return MigrationSource::create([
            'name' => 'Legacy DB',
            'driver' => 'sqlite',
            'database' => $this->sourceDbPath,
        ]);
    }

    private function createEventsMapping(MigrationSource $source): MigrationMapping
    {
        return MigrationMapping::create([
            'migration_source_id' => $source->id,
            'name' => 'Legacy events',
            'target' => 'events',
            'source_table' => 'treffen',
            'field_map' => [
                'title' => ['source' => 'location', 'transform' => 'html_decode'],
                'description' => ['source' => 'bericht'],
                'startDate' => ['source' => 'starttag', 'transform' => 'date', 'format' => 'Ymd'],
                'startTime' => ['source' => 'startzeit', 'transform' => 'time', 'format' => 'Hi'],
                'lat' => ['source' => 'x', 'transform' => 'float'],
                'lng' => ['source' => 'y', 'transform' => 'float'],
                'album' => ['source' => 'foto_topic'],
                'user_id' => ['default' => 1],
                'event_type_id' => ['default' => 1],
            ],
        ]);
    }

    public function test_source_can_be_tested_and_introspected(): void
    {
        $source = $this->createSource();

        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/admin/migrations/sources/{$source->id}/test")
            ->assertStatus(200)
            ->assertJson(['ok' => true, 'tables' => 1]);

        $tables = $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/admin/migrations/sources/{$source->id}/tables")
            ->assertStatus(200)
            ->json('tables');
        $this->assertContains('treffen', $tables);

        $columns = $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/admin/migrations/sources/{$source->id}/tables/treffen/columns")
            ->assertStatus(200)
            ->json();
        $this->assertSame(3, $columns['rowCount']);
        $this->assertContains('starttag', array_column($columns['columns'], 'name'));
        $this->assertSame('Town Hall &amp; Garden', $columns['sample']['location']);
    }

    public function test_unknown_tables_are_rejected(): void
    {
        $source = $this->createSource();

        $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/admin/migrations/sources/{$source->id}/tables/sqlite_master; DROP TABLE x/columns")
            ->assertStatus(404);
    }

    public function test_preview_maps_rows_without_writing(): void
    {
        $mapping = $this->createEventsMapping($this->createSource());

        $preview = $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/admin/migrations/mappings/{$mapping->id}/preview")
            ->assertStatus(200)
            ->json();

        $this->assertSame(3, $preview['total']);
        $this->assertSame('Town Hall & Garden', $preview['rows'][0]['mapped']['title']);
        $this->assertSame('2024-03-15', $preview['rows'][0]['mapped']['startDate']);
        $this->assertSame('18:30:00', $preview['rows'][0]['mapped']['startTime']);
        $this->assertSame([], $preview['rows'][0]['errors']);

        // The row without a date fails the required-field validation.
        $this->assertNotEmpty($preview['rows'][2]['errors']);

        $this->assertSame(0, Event::count());
    }

    public function test_run_imports_valid_rows_and_reports_progress(): void
    {
        $mapping = $this->createEventsMapping($this->createSource());

        $batchId = $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/admin/migrations/mappings/{$mapping->id}/run")
            ->assertStatus(200)
            ->json('batchId');

        // sync queue: the import already ran.
        $this->assertSame(2, Event::count());

        $event = Event::whereDate('startDate', '2024-03-15')->firstOrFail();
        $this->assertSame('Town Hall & Garden', $event->title);
        $details = $event->details()->first();
        $this->assertEquals(52.5, (float) $details->lat);
        // Album name lands in the details options for the Link Gallery step.
        $this->assertSame('Hanau Juni 2004', json_decode($details->options)->albumName);

        $status = $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/admin/migrations/status/{$batchId}")
            ->assertStatus(200)
            ->json();

        $this->assertSame('completed', $status['status']);
        $this->assertSame(1, $status['migrations'][0]['errors']); // the broken row
    }

    /**
     * MediaWiki spreads a page over page → revision → text; categories live
     * in the wikitext. This exercises the join + filter options and the
     * wiki_pages target end to end.
     */
    public function test_mediawiki_wiki_pages_import_with_joins_and_filters(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');

        // Image archive: one existing file; a second ref points nowhere.
        $imagesPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'wikiimg_' . uniqid();
        mkdir($imagesPath, 0777, true);
        file_put_contents($imagesPath . DIRECTORY_SEPARATOR . 'Watch_badge.jpg', 'jpg-bytes');

        $dbPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mediawiki_' . uniqid() . '.sqlite';
        $pdo = new PDO('sqlite:' . $dbPath);
        $pdo->exec('CREATE TABLE page (page_id INTEGER, page_namespace INTEGER, page_title TEXT, page_is_redirect INTEGER, page_latest INTEGER)');
        $pdo->exec('CREATE TABLE revision (rev_id INTEGER, rev_page INTEGER, rev_timestamp TEXT, rev_text_id INTEGER)');
        $pdo->exec('CREATE TABLE "text" (old_id INTEGER, old_text TEXT)');

        $pdo->exec("INSERT INTO page VALUES (1, 0, 'Night_Watch', 0, 10)");
        $pdo->exec("INSERT INTO page VALUES (2, 1, 'Diskussion_Seite', 0, 11)"); // talk namespace — filtered out
        $pdo->exec("INSERT INTO page VALUES (3, 0, 'Old_Name', 1, 12)");         // redirect

        $pdo->exec("INSERT INTO revision VALUES (10, 1, '20240115120000', 100)");
        $pdo->exec("INSERT INTO revision VALUES (11, 2, '20240116120000', 101)");
        $pdo->exec("INSERT INTO revision VALUES (12, 3, '20240117120000', 102)");

        $wikitext = "== History ==\nThe '''watch''' patrols [[Ankh-Morpork|the city]].\n[[Bild:Watch badge.jpg|thumb|Das Abzeichen]]\n[[Bild:Lost file.jpg|gone]]\n* Vimes\n* Carrot\n[[Kategorie:Orga]]";
        $insert = $pdo->prepare('INSERT INTO "text" VALUES (?, ?)');
        $insert->execute([100, $wikitext]);
        $insert->execute([101, 'talk page text']);
        $insert->execute([102, '#REDIRECT [[Night Watch]]']);
        unset($insert, $pdo);

        try {
            $source = MigrationSource::create([
                'name' => 'MediaWiki',
                'driver' => 'sqlite',
                'database' => $dbPath,
            ]);

            $mapping = MigrationMapping::create([
                'migration_source_id' => $source->id,
                'name' => 'MediaWiki pages',
                'target' => 'wiki_pages',
                'source_table' => 'page',
                'field_map' => [
                    'title' => ['source' => 'page_title', 'transform' => 'underscores_to_spaces'],
                    'content' => ['source' => 'old_text'],
                    'images_path' => ['default' => $imagesPath],
                    'status' => ['source' => 'page_is_redirect', 'transform' => 'bool'],
                    'locale' => ['default' => 'de'],
                    'user_id' => ['default' => $this->admin->id],
                    'created_at' => ['source' => 'rev_timestamp', 'transform' => 'datetime', 'format' => 'YmdHis'],
                ],
                'options' => [
                    'joins' => [
                        ['table' => 'revision', 'type' => 'inner', 'first' => 'revision.rev_id', 'operator' => '=', 'second' => 'page.page_latest'],
                        ['table' => 'text', 'type' => 'inner', 'first' => 'text.old_id', 'operator' => '=', 'second' => 'revision.rev_text_id'],
                    ],
                    'wheres' => [
                        ['column' => 'page_namespace', 'operator' => '=', 'value' => '0'],
                    ],
                ],
            ]);

            // Preview resolves the joins and honours the namespace filter.
            $preview = $this->actingAs($this->admin, 'sanctum')
                ->postJson("/api/admin/migrations/mappings/{$mapping->id}/preview")
                ->assertStatus(200)
                ->json();

            $this->assertSame(2, $preview['total']);
            $this->assertSame('Night Watch', $preview['rows'][0]['mapped']['title']);
            $this->assertStringContainsString('watch', $preview['rows'][0]['mapped']['content']);
            $this->assertSame('2024-01-15 12:00:00', $preview['rows'][0]['mapped']['created_at']);
            $this->assertSame(0, Page::count());

            // Actual import (sync queue).
            $this->actingAs($this->admin, 'sanctum')
                ->postJson("/api/admin/migrations/mappings/{$mapping->id}/run")
                ->assertStatus(200);

            $this->assertSame(2, Page::count());

            // title/content land in the translation tables, under the mapped locale.
            $page = Page::whereTranslation('title', 'Night Watch')->firstOrFail();
            $content = $page->translate('de')->content;
            $this->assertSame('Night Watch', $page->translate('de')->title);
            $this->assertStringContainsString('<h2', $content);
            $this->assertStringContainsString('<strong class="highlight">watch</strong>', $content);
            $this->assertStringContainsString('<a href="/wiki/ankh-morpork">the city</a>', $content);
            $this->assertStringContainsString('<li>Vimes</li>', $content);
            $this->assertStringNotContainsString('[[Kategorie', $content);
            // The existing image attached as page media with its caption…
            $media = $page->getMedia('images');
            $this->assertCount(1, $media);
            $this->assertSame('Watch_badge.jpg', $media[0]->file_name);
            $this->assertStringContainsString('alt="Das Abzeichen"', $content);
            $this->assertStringContainsString($media[0]->getUrl(), $content);
            // …the lost one was dropped without leaving raw markup.
            $this->assertStringNotContainsString('[[Bild', $content);
            $this->assertStringNotContainsString('Lost_file', $content);
            $this->assertTrue($page->hasCategory('Orga', 'wiki'));
            $this->assertSame('2024-01-15 12:00:00', $page->created_at->format('Y-m-d H:i:s'));

            $wiki = Wiki::where('slug', 'night-watch')->firstOrFail();
            $this->assertSame('Night Watch', $wiki->translate('de')->title);
            $this->assertNull($wiki->status);
            $this->assertTrue($wiki->isApproved());

            $redirect = Wiki::where('slug', 'old-name')->firstOrFail();
            $this->assertSame('redirect', $redirect->status);

            // Talk-namespace page was filtered out.
            $this->assertSame(0, Wiki::where('slug', 'diskussion-seite')->count());

            // Re-running skips already imported slugs instead of duplicating.
            $this->actingAs($this->admin, 'sanctum')
                ->postJson("/api/admin/migrations/mappings/{$mapping->id}/run")
                ->assertStatus(200);
            $this->assertSame(2, Page::count());
        } finally {
            @unlink($imagesPath . DIRECTORY_SEPARATOR . 'Watch_badge.jpg');
            @rmdir($imagesPath);
            @unlink($dbPath);
        }
    }

    public function test_cancel_stops_pending_and_running_migrations(): void
    {
        $mapping = $this->createEventsMapping($this->createSource());
        $batchId = (string) Str::uuid();

        $running = MigrationLog::create([
            'batch_id' => $batchId,
            'migration_key' => GenericImportJob::migrationKeyFor($mapping->id),
            'migration_name' => 'Legacy events',
            'status' => 'running',
        ]);
        $pending = MigrationLog::create([
            'batch_id' => $batchId,
            'migration_key' => 'events',
            'migration_name' => 'Events',
            'status' => 'pending',
        ]);

        // Cancel marks BOTH pending and running logs.
        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/admin/migrations/cancel/{$batchId}")
            ->assertStatus(200)
            ->assertJson(['cancelled' => 2]);

        $this->assertSame('failed', $running->fresh()->status);
        $this->assertSame('failed', $pending->fresh()->status);

        // A job whose log was cancelled while still queued must not import.
        dispatch(new GenericImportJob($batchId, $running->id, $mapping->id));

        $this->assertSame(0, Event::count());
        $this->assertSame('failed', $running->fresh()->status);
        $logMessages = array_column($running->fresh()->logs ?? [], 'message');
        $this->assertContains('Skipped: migration was cancelled before it started', $logMessages);
    }

    /**
     * Regression: collections keep their name in collection_translations —
     * linking galleries to events must match via the translation, not a
     * (removed) collections.name column.
     */
    public function test_link_gallery_job_matches_collections_via_translation(): void
    {
        $event = new Event();
        $event->title = 'Sommerfest';
        $event->user_id = $this->admin->id;
        $event->event_type_id = 1;
        $event->startDate = '2004-06-01';
        $event->endDate = '2004-06-01';
        $event->save();
        $event->details()->create([
            'lat' => 0,
            'lng' => 0,
            'options' => json_encode(['albumName' => 'Hanau Juni 2004']),
        ]);

        $collection = new Collection(['user_id' => $this->admin->id]);
        $collection->name = 'Hanau Juni 2004';
        $collection->save();

        $batchId = (string) Str::uuid();
        $log = MigrationLog::create([
            'batch_id' => $batchId,
            'migration_key' => 'linkGallery',
            'migration_name' => 'Link Gallery to Events',
            'status' => 'pending',
        ]);

        dispatch(new MigrateLinkGalleryJob($batchId, $log->id));

        $log = $log->fresh();
        $this->assertSame('completed', $log->status);
        $messages = array_column($log->logs ?? [], 'message');
        $this->assertContains('Link Gallery complete: 1 linked, 0 not found', $messages);
    }

    public function test_wiki_terms_import_builds_the_category_hierarchy(): void
    {
        $dbPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'wiki_terms_' . uniqid() . '.sqlite';
        $pdo = new PDO('sqlite:' . $dbPath);
        $pdo->exec('CREATE TABLE kategorien (name TEXT, beschreibung TEXT, parent TEXT)');
        $insert = $pdo->prepare('INSERT INTO kategorien VALUES (?, ?, ?)');
        $insert->execute(['Orga', "== Info ==\nDie '''Organisation'''.", null]);
        $insert->execute(['Treffen_Archiv', null, 'Orga']);
        unset($insert, $pdo);

        try {
            $source = MigrationSource::create(['name' => 'Wiki cats', 'driver' => 'sqlite', 'database' => $dbPath]);
            $mapping = MigrationMapping::create([
                'migration_source_id' => $source->id,
                'name' => 'Wiki categories',
                'target' => 'wiki_terms',
                'source_table' => 'kategorien',
                'field_map' => [
                    'name' => ['source' => 'name'],
                    'description' => ['source' => 'beschreibung'],
                    'parent' => ['source' => 'parent'],
                ],
            ]);

            $this->actingAs($this->admin, 'sanctum')
                ->postJson("/api/admin/migrations/mappings/{$mapping->id}/run")
                ->assertStatus(200);

            $orga = \App\Models\Tag\Term::whereTranslation('title', 'Orga')->firstOrFail();
            $orgaTax = \App\Models\Tag\Taxonomy::where('taxonomy', 'wiki')->where('term_id', $orga->id)->firstOrFail();
            $this->assertStringContainsString('<h2', $orgaTax->description);
            $this->assertStringContainsString('<strong class="highlight">Organisation</strong>', $orgaTax->description);

            // Child hangs below its parent, underscores become spaces.
            $child = \App\Models\Tag\Term::whereTranslation('title', 'Treffen Archiv')->firstOrFail();
            $childTax = \App\Models\Tag\Taxonomy::where('taxonomy', 'wiki')->where('term_id', $child->id)->firstOrFail();
            $this->assertSame($orgaTax->id, $childTax->parent_id);
        } finally {
            @unlink($dbPath);
        }
    }

    public function test_gallery_collections_and_images_import_from_folder(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');

        // Image archive on "this server": {folded topic}/{id}.jpg
        $archive = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gallery_' . uniqid();
        mkdir($archive . DIRECTORY_SEPARATOR . 'Gruene Wiese', 0777, true);
        file_put_contents($archive . DIRECTORY_SEPARATOR . 'Gruene Wiese' . DIRECTORY_SEPARATOR . '1.jpg', 'jpg-bytes-1');
        file_put_contents($archive . DIRECTORY_SEPARATOR . 'Gruene Wiese' . DIRECTORY_SEPARATOR . '2.jpg', 'jpg-bytes-2');

        $dbPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bilder_' . uniqid() . '.sqlite';
        $pdo = new PDO('sqlite:' . $dbPath);
        $pdo->exec('CREATE TABLE bilder (id INTEGER, topic TEXT, info TEXT, uploader TEXT, datum TEXT)');
        $pdo->exec("INSERT INTO bilder VALUES (1, 'Grüne Wiese', 'Erstes Bild', 'madita', '2004-06-01 12:00:00')");
        $pdo->exec("INSERT INTO bilder VALUES (2, 'Grüne Wiese', NULL, 'madita', '2004-06-01 12:05:00')");
        $pdo->exec("INSERT INTO bilder VALUES (3, 'Grüne Wiese', 'Fehlt', 'madita', '2004-06-01 12:10:00')"); // file missing
        unset($pdo);

        try {
            $source = MigrationSource::create(['name' => 'Bilder', 'driver' => 'sqlite', 'database' => $dbPath]);

            // Collections first: one per distinct topic (duplicates skipped).
            $collections = MigrationMapping::create([
                'migration_source_id' => $source->id,
                'name' => 'Albums',
                'target' => 'gallery_collections',
                'source_table' => 'bilder',
                'field_map' => [
                    'name' => ['source' => 'topic'],
                    'user_id' => ['default' => 1],
                    'created_at' => ['source' => 'datum', 'transform' => 'datetime'],
                ],
            ]);
            $this->actingAs($this->admin, 'sanctum')
                ->postJson("/api/admin/migrations/mappings/{$collections->id}/run")
                ->assertStatus(200);

            $this->assertSame(1, Collection::count());
            $collection = Collection::whereTranslation('name', 'Grüne Wiese')->firstOrFail();

            // Then the files, resolved via a path template.
            $images = MigrationMapping::create([
                'migration_source_id' => $source->id,
                'name' => 'Album images',
                'target' => 'gallery_images',
                'source_table' => 'bilder',
                'field_map' => [
                    'collection' => ['source' => 'topic'],
                    'base_path' => ['default' => $archive],
                    'file' => ['template' => '{topic|fold}/{id}.jpg'],
                    'caption' => ['source' => 'info'],
                    'uploader' => ['source' => 'uploader'],
                    'created_at' => ['source' => 'datum', 'transform' => 'datetime'],
                ],
            ]);
            $this->actingAs($this->admin, 'sanctum')
                ->postJson("/api/admin/migrations/mappings/{$images->id}/run")
                ->assertStatus(200);

            $media = $collection->getMedia('gallery');
            $this->assertCount(2, $media); // the third file does not exist → row error
            $this->assertSame('Erstes Bild', $media[0]->getCustomProperty('caption'));
            $this->assertSame('madita', $media[0]->getCustomProperty('uploader'));

            // Re-running skips already-attached files instead of duplicating.
            $this->actingAs($this->admin, 'sanctum')
                ->postJson("/api/admin/migrations/mappings/{$images->id}/run")
                ->assertStatus(200);
            $this->assertCount(2, $collection->fresh()->getMedia('gallery'));
        } finally {
            @unlink($dbPath);
            @unlink($archive . DIRECTORY_SEPARATOR . 'Gruene Wiese' . DIRECTORY_SEPARATOR . '1.jpg');
            @unlink($archive . DIRECTORY_SEPARATOR . 'Gruene Wiese' . DIRECTORY_SEPARATOR . '2.jpg');
            @rmdir($archive . DIRECTORY_SEPARATOR . 'Gruene Wiese');
            @rmdir($archive);
        }
    }

    public function test_import_writes_translations_to_the_mapping_locale(): void
    {
        $mapping = $this->createEventsMapping($this->createSource());
        $mapping->update(['options' => ['locale' => 'de']]);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/admin/migrations/mappings/{$mapping->id}/run")
            ->assertStatus(200);

        $event = Event::whereDate('startDate', '2024-03-15')->firstOrFail();
        $this->assertNotNull($event->translate('de'));
        $this->assertSame('Town Hall & Garden', $event->translate('de')->title);

        // The worker's locale is restored after the run.
        $this->assertNotSame('de', app()->getLocale());
    }

    public function test_mappings_can_be_imported_and_exported_as_json(): void
    {
        $this->createSource(); // named "Legacy DB"

        $payload = [
            'mappings' => [
                [
                    'source' => 'Legacy DB',
                    'name' => 'Imported events',
                    'target' => 'events',
                    'source_table' => 'treffen',
                    'field_map' => [
                        'title' => ['source' => 'location', 'transform' => 'html_decode'],
                        'startDate' => ['source' => 'starttag', 'transform' => 'date', 'format' => 'Ymd'],
                        'user_id' => ['default' => 1],
                        'event_type_id' => ['default' => 1],
                    ],
                    'options' => [
                        'wheres' => [['column' => 'starttag', 'operator' => '!=', 'value' => '']],
                    ],
                ],
                [
                    'source' => 'No Such Source',
                    'name' => 'Broken mapping',
                    'target' => 'events',
                    'source_table' => 'x',
                    'field_map' => ['title' => ['source' => 'y']],
                ],
            ],
        ];

        $result = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/admin/migrations/mappings/import', $payload)
            ->assertStatus(200)
            ->json();

        $this->assertSame(1, $result['created']);
        $this->assertSame(0, $result['updated']);
        $this->assertCount(1, $result['errors']);
        $this->assertStringContainsString('No Such Source', $result['errors'][0]);

        $mapping = MigrationMapping::where('name', 'Imported events')->firstOrFail();
        $this->assertSame('events', $mapping->target);
        $this->assertSame('html_decode', $mapping->field_map['title']['transform']);

        // Re-importing the same JSON updates instead of duplicating.
        $payload['mappings'][0]['field_map']['description'] = ['source' => 'bericht'];
        $again = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/admin/migrations/mappings/import', $payload)
            ->assertStatus(200)
            ->json();
        $this->assertSame(0, $again['created']);
        $this->assertSame(1, $again['updated']);
        $this->assertSame(1, MigrationMapping::where('name', 'Imported events')->count());
        $this->assertSame('bericht', $mapping->fresh()->field_map['description']['source']);

        // Export round-trips the same shape (source referenced by name).
        $export = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/migrations/mappings/export')
            ->assertStatus(200)
            ->json();
        $this->assertSame('Legacy DB', $export['mappings'][0]['source']);
        $this->assertSame('Imported events', $export['mappings'][0]['name']);
        $this->assertArrayHasKey('wheres', $export['mappings'][0]['options']);

        // Local (untracked) mapping sets in docs/ must stay importable.
        $local = base_path('docs/migration-mappings.stadtwache.json');
        if (file_exists($local)) {
            $shipped = json_decode(file_get_contents($local), true);
            $this->assertIsArray($shipped['mappings'] ?? null, 'docs/migration-mappings.stadtwache.json is not valid mapping JSON');
        }
    }

    public function test_cli_command_runs_a_mapping_by_name(): void
    {
        $this->createEventsMapping($this->createSource());

        // Completes despite the one broken source row (logged as row error).
        $this->artisan('migration:run-mapping', ['mapping' => 'Legacy events'])
            ->assertExitCode(0);

        $this->assertSame(2, Event::count());

        $log = MigrationLog::orderByDesc('id')->first();
        $this->assertSame('completed', $log->status);
    }

    /**
     * Full legacy-account cycle: imports record the old owner's username;
     * a registered user files a claim (ticket); the admin assigns the
     * legacy name — content ownership moves and the ticket is resolved.
     */
    public function test_legacy_owner_claim_and_assignment_cycle(): void
    {
        // Import events whose mapping records the legacy owner.
        $source = $this->createSource();
        $mapping = $this->createEventsMapping($source);
        $fieldMap = $mapping->field_map;
        $fieldMap['legacy_owner'] = ['default' => 'OldVimes'];
        $fieldMap['legacy_source'] = ['default' => 'treffen'];
        $mapping->update(['field_map' => $fieldMap]);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/admin/migrations/mappings/{$mapping->id}/run")
            ->assertStatus(200);

        $this->assertSame(2, \App\Models\Migration\MigrationAttribution::where('legacy_username', 'OldVimes')->where('legacy_source', 'treffen')->count());

        // The same username in a DIFFERENT legacy system is a separate identity.
        $otherSystemEvent = new Event();
        $otherSystemEvent->title = 'Other system event';
        $otherSystemEvent->user_id = 1;
        $otherSystemEvent->event_type_id = 1;
        $otherSystemEvent->startDate = '2020-01-01';
        $otherSystemEvent->endDate = '2020-01-01';
        $otherSystemEvent->save();
        \App\Models\Migration\MigrationAttribution::record($otherSystemEvent, 'OldVimes', 'forum');

        // The returning user checks and claims their legacy account.
        $vimes = User::factory()->create(['username' => 'vimes']);

        $preview = $this->actingAs($vimes, 'sanctum')
            ->postJson('/api/account/legacy-claim/preview', ['legacy_username' => 'OldVimes'])
            ->assertStatus(200)
            ->json();
        $this->assertTrue($preview['found']);
        $this->assertSame(3, $preview['total']);
        // …with a per-system breakdown.
        $this->assertSame(2, $preview['sources']['treffen']['total']);
        $this->assertSame(1, $preview['sources']['forum']['total']);

        $this->actingAs($vimes, 'sanctum')
            ->postJson('/api/account/legacy-claim', [
                'legacy_username' => 'OldVimes',
                'legacy_email' => 'old-vimes@example.org',
                'legacy_user_id' => '4711',
                'message' => 'That was me!',
            ])
            ->assertStatus(201);

        // Duplicate claims are rejected.
        $this->actingAs($vimes, 'sanctum')
            ->postJson('/api/account/legacy-claim', ['legacy_username' => 'OldVimes'])
            ->assertStatus(409);

        // A legacy-user directory entry backs the treffen identity: it
        // carries the old e-mail, which matches vimes' registered e-mail —
        // so the listing marks the claim as e-mail-verified and suggests
        // the match even without a claim.
        \App\Models\Migration\MigrationLegacyUser::create([
            'legacy_source' => 'treffen',
            'username' => 'OldVimes',
            'email' => $vimes->email,
            'legacy_user_id' => '4711',
        ]);

        // Users can identify the old account by its e-mail instead of the
        // username: the directory resolves it to "OldVimes" (case-insensitive).
        $byEmail = $this->actingAs($vimes, 'sanctum')
            ->postJson('/api/account/legacy-claim/preview', ['legacy_email' => mb_strtoupper($vimes->email)])
            ->assertStatus(200)
            ->json();
        $this->assertTrue($byEmail['found']);
        $this->assertTrue($byEmail['email_known']);
        $this->assertSame('OldVimes', $byEmail['legacy_username']);
        $this->assertSame(3, $byEmail['total']);
        // An e-mail nobody used on the old site resolves to nothing…
        $unknown = $this->actingAs($vimes, 'sanctum')
            ->postJson('/api/account/legacy-claim/preview', ['legacy_email' => 'nobody@example.org'])
            ->assertStatus(200)
            ->json();
        $this->assertFalse($unknown['found']);
        $this->assertFalse($unknown['email_known']);
        $this->assertNull($unknown['legacy_username']);
        // …and cannot be claimed; neither username nor e-mail is rejected.
        $this->actingAs($vimes, 'sanctum')
            ->postJson('/api/account/legacy-claim', ['legacy_email' => 'nobody@example.org'])
            ->assertStatus(422);
        $this->actingAs($vimes, 'sanctum')
            ->postJson('/api/account/legacy-claim', ['message' => 'no identity'])
            ->assertStatus(422);
        // An e-mail-only claim for the same account is the same claim (409).
        $this->actingAs($vimes, 'sanctum')
            ->postJson('/api/account/legacy-claim', ['legacy_email' => $vimes->email])
            ->assertStatus(409);
        // An e-mail-only claim for another directory account names the
        // resolved username on the ticket, e-mail kept as proof.
        \App\Models\Migration\MigrationLegacyUser::create([
            'legacy_source' => 'forum',
            'username' => 'OldCarrot',
            'email' => 'carrot-old@example.org',
        ]);
        $carrotClaim = $this->actingAs($vimes, 'sanctum')
            ->postJson('/api/account/legacy-claim', ['legacy_email' => 'Carrot-Old@example.org'])
            ->assertStatus(201)
            ->json('ticket');
        $this->assertSame('OldCarrot', $carrotClaim['metadata']['legacy_username']);
        $this->assertSame('Carrot-Old@example.org', $carrotClaim['metadata']['legacy_email']);

        // The admin sees one row PER SYSTEM, both showing the open claim…
        $listing = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/migrations/legacy-users')
            ->assertStatus(200)
            ->json('legacyUsers');
        $rows = collect($listing)->where('legacy_username', 'OldVimes');
        $this->assertCount(2, $rows);
        $treffenRow = $rows->firstWhere('legacy_source', 'treffen');
        $this->assertSame(2, $treffenRow['items']);
        $this->assertSame('vimes', $treffenRow['claim']['user']['username']);
        $this->assertNull($treffenRow['assigned_user']);
        // Directory data: e-mail shown, claim verified, match suggested.
        $this->assertSame($vimes->email, $treffenRow['email']);
        $this->assertTrue($treffenRow['claim']['email_verified']);
        // The provided member id matches the directory → id-verified, and
        // the proof travels with the claim for the admin to see.
        $this->assertTrue($treffenRow['claim']['id_verified']);
        $this->assertSame('4711', $treffenRow['claim']['legacy_user_id']);
        $this->assertSame('old-vimes@example.org', $treffenRow['claim']['legacy_email']);
        $this->assertSame('4711', $treffenRow['legacy_user_id']);
        $this->assertSame('vimes', $treffenRow['suggested_user']['username']);
        // The forum identity has no directory entry — nothing verified there.
        $forumRow = $rows->firstWhere('legacy_source', 'forum');
        $this->assertNull($forumRow['email']);
        $this->assertFalse($forumRow['claim']['email_verified']);

        // …and assigns only the treffen identity.
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/admin/migrations/legacy-users/assign', [
                'legacy_username' => 'OldVimes',
                'legacy_source' => 'treffen',
                'user' => 'vimes',
            ])
            ->assertStatus(200)
            ->assertJsonPath('reassigned.Event', 2);

        // treffen content moved; the forum identity stayed untouched.
        $this->assertSame(2, Event::where('user_id', $vimes->id)->count());
        $this->assertNotSame($vimes->id, $otherSystemEvent->fresh()->user_id);

        // The ticket stays open while the forum part is unassigned…
        $ticket = \App\Models\Ticket\Ticket::whereHas('ticketType', fn ($q) => $q->where('slug', 'legacy-account-claim'))->first();
        $this->assertSame('open', $ticket->status);

        // …and resolves after the last system is assigned.
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/admin/migrations/legacy-users/assign', [
                'legacy_username' => 'OldVimes',
                'legacy_source' => 'forum',
                'user' => 'vimes',
            ])
            ->assertStatus(200);
        $this->assertSame('resolved', $ticket->fresh()->status);

        $listing = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/migrations/legacy-users')
            ->json('legacyUsers');
        $this->assertSame(
            'vimes',
            collect($listing)->where('legacy_username', 'OldVimes')->firstWhere('legacy_source', 'treffen')['assigned_user']['username']
        );

        // Unknown target user is a clean 422.
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/admin/migrations/legacy-users/assign', [
                'legacy_username' => 'OldVimes',
                'legacy_source' => 'treffen',
                'user' => 'nobody-here',
            ])
            ->assertStatus(422);
    }

    /**
     * phpBB-shaped forum import: threads from topics (first post = body,
     * category from the forum table), replies linked via the legacy topic
     * id, first posts filtered out by column comparison, BBCode converted,
     * and re-runs skipping everything already imported.
     */
    public function test_phpbb_forum_threads_and_posts_import(): void
    {
        $dbPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'phpbb_' . uniqid() . '.sqlite';
        $pdo = new PDO('sqlite:' . $dbPath);
        $pdo->exec('CREATE TABLE forums (forum_id INTEGER, parent_id INTEGER, forum_name TEXT, forum_desc TEXT, forum_type INTEGER, left_id INTEGER)');
        $pdo->exec('CREATE TABLE topics (topic_id INTEGER, forum_id INTEGER, topic_title TEXT, topic_first_post_id INTEGER, topic_first_poster_name TEXT, topic_time INTEGER, topic_status INTEGER, topic_type INTEGER, topic_views INTEGER, topic_visibility INTEGER, topic_moved_id INTEGER)');
        $pdo->exec('CREATE TABLE posts (post_id INTEGER, topic_id INTEGER, poster_name TEXT, post_text TEXT, post_time INTEGER, post_visibility INTEGER)');

        $pdo->exec("INSERT INTO forums VALUES (5, 0, 'Wache-Foren', 'Alles rund um die Wache', 0, 1)");
        $pdo->exec("INSERT INTO forums VALUES (1, 5, 'Taverne', '', 1, 2)");
        $pdo->exec("INSERT INTO forums VALUES (6, 0, 'Linkliste', '', 2, 3)"); // type 2 = link, filtered
        $pdo->exec("INSERT INTO topics VALUES (10, 1, 'Muffins &amp; Kekse', 100, 'Laiza', 1200000000, 0, 1, 42, 1, 0)");
        $pdo->exec("INSERT INTO topics VALUES (11, 1, 'Hidden', 102, 'X', 1200000000, 0, 0, 0, 0, 0)"); // invisible

        $insert = $pdo->prepare('INSERT INTO posts VALUES (?, ?, ?, ?, ?, ?)');
        $insert->execute([100, 10, 'Laiza', '<r>Wer mag <B><s>[b]</s>Muffins<e>[/b]</e></B>?</r>', 1200000000, 1]);
        $insert->execute([101, 10, 'Vimes', '<r><QUOTE author="Laiza"><s>[quote]</s>Wer mag Muffins?<e>[/quote]</e></QUOTE>Ich!</r>', 1200000500, 1]);
        $insert->execute([102, 11, 'X', 'invisible topic post', 1200000000, 1]);
        unset($insert, $pdo);

        try {
            $source = MigrationSource::create(['name' => 'phpBB', 'driver' => 'sqlite', 'database' => $dbPath]);

            $categories = MigrationMapping::create([
                'migration_source_id' => $source->id,
                'name' => 'phpBB categories',
                'target' => 'forum_categories',
                'source_table' => 'forums',
                'field_map' => [
                    'name' => ['source' => 'forum_name'],
                    'description' => ['source' => 'forum_desc'],
                    'legacy_id' => ['source' => 'forum_id'],
                    'parent_legacy_id' => ['source' => 'parent_id'],
                    'position' => ['source' => 'left_id', 'transform' => 'int'],
                ],
                'options' => [
                    'wheres' => [['column' => 'forum_type', 'operator' => '!=', 'value' => '2']],
                    'order_by' => ['column' => 'left_id', 'direction' => 'asc'],
                ],
            ]);

            $this->actingAs($this->admin, 'sanctum')
                ->postJson("/api/admin/migrations/mappings/{$categories->id}/run")
                ->assertStatus(200);

            // Container + forum imported with hierarchy; the link skipped.
            $parentTax = \App\Models\Tag\Taxonomy::where('taxonomy', 'forum_cat')
                ->whereHas('term', fn ($q) => $q->whereTranslation('title', 'Wache-Foren'))->firstOrFail();
            $taverneTax = \App\Models\Tag\Taxonomy::where('taxonomy', 'forum_cat')
                ->whereHas('term', fn ($q) => $q->whereTranslation('title', 'Taverne'))->firstOrFail();
            $this->assertSame($parentTax->id, $taverneTax->parent_id);
            $this->assertStringContainsString('Alles rund um die Wache', (string) $parentTax->description);
            $this->assertSame(0, \App\Models\Tag\Taxonomy::where('taxonomy', 'forum_cat')
                ->whereHas('term', fn ($q) => $q->whereTranslation('title', 'Linkliste'))->count());

            $threads = MigrationMapping::create([
                'migration_source_id' => $source->id,
                'name' => 'phpBB threads',
                'target' => 'forum_threads',
                'source_table' => 'topics',
                'field_map' => [
                    'title' => ['source' => 'topic_title', 'transform' => 'html_decode'],
                    'body' => ['source' => 'post_text'],
                    'category' => ['source' => 'forum_name'],
                    'legacy_id' => ['source' => 'topic_id'],
                    'is_pinned' => ['source' => 'topic_type', 'transform' => 'int'],
                    'view_count' => ['source' => 'topic_views', 'transform' => 'int'],
                    'legacy_owner' => ['source' => 'topic_first_poster_name'],
                    'legacy_source' => ['default' => 'forum'],
                    'created_at' => ['source' => 'topic_time', 'transform' => 'datetime', 'format' => 'U'],
                ],
                'options' => [
                    'joins' => [
                        ['table' => 'forums', 'type' => 'inner', 'first' => 'forums.forum_id', 'operator' => '=', 'second' => 'topics.forum_id'],
                        ['table' => 'posts', 'type' => 'inner', 'first' => 'posts.post_id', 'operator' => '=', 'second' => 'topics.topic_first_post_id'],
                    ],
                    'wheres' => [
                        ['column' => 'topic_visibility', 'operator' => '=', 'value' => '1'],
                    ],
                ],
            ]);

            $posts = MigrationMapping::create([
                'migration_source_id' => $source->id,
                'name' => 'phpBB posts',
                'target' => 'forum_posts',
                'source_table' => 'posts',
                'field_map' => [
                    'thread_legacy_id' => ['source' => 'topic_id'],
                    'body' => ['source' => 'post_text'],
                    'legacy_id' => ['source' => 'post_id'],
                    'legacy_owner' => ['source' => 'poster_name'],
                    'legacy_source' => ['default' => 'forum'],
                    'created_at' => ['source' => 'post_time', 'transform' => 'datetime', 'format' => 'U'],
                ],
                'options' => [
                    'joins' => [
                        ['table' => 'topics', 'type' => 'inner', 'first' => 'topics.topic_id', 'operator' => '=', 'second' => 'posts.topic_id'],
                    ],
                    'wheres' => [
                        ['column' => 'topic_visibility', 'operator' => '=', 'value' => '1'],
                        ['column' => 'posts.post_id', 'operator' => '!=', 'value' => 'topics.topic_first_post_id', 'compare' => 'column'],
                    ],
                ],
            ]);

            $this->actingAs($this->admin, 'sanctum')
                ->postJson("/api/admin/migrations/mappings/{$threads->id}/run")
                ->assertStatus(200);

            // Only the visible topic imported; category created; BBCode converted.
            $this->assertSame(1, \App\Models\Forum\ForumThread::count());
            $thread = \App\Models\Forum\ForumThread::first();
            $this->assertSame('Muffins & Kekse', $thread->title);
            $this->assertStringContainsString('<strong>Muffins</strong>', $thread->body);
            $this->assertTrue($thread->is_pinned);
            $this->assertSame(42, $thread->view_count);
            $this->assertSame('Taverne', $thread->category->term->title);
            $this->assertSame('2008-01-10 21:20:00', $thread->created_at->format('Y-m-d H:i:s'));

            $this->actingAs($this->admin, 'sanctum')
                ->postJson("/api/admin/migrations/mappings/{$posts->id}/run")
                ->assertStatus(200);

            // Only the reply imported (first post filtered by column compare,
            // invisible topic's post filtered by the visibility where).
            $this->assertSame(1, \App\Models\Forum\ForumPost::count());
            $post = \App\Models\Forum\ForumPost::first();
            $this->assertSame($thread->id, $post->thread_id);
            // Original posters stay visible without importing accounts.
            $this->assertSame('Laiza', $thread->display_author);
            $this->assertSame('Vimes', $post->display_author);
            $this->assertStringContainsString('<blockquote><p><strong>Laiza:</strong></p>', $post->body);
            $this->assertStringContainsString('Ich!', $post->body);
            $this->assertSame('2008-01-10 21:28:20', $post->created_at->format('Y-m-d H:i:s'));
            $this->assertSame('2008-01-10 21:28:20', $thread->fresh()->last_post_at->format('Y-m-d H:i:s'));

            // Poster attribution recorded per identity.
            $this->assertSame(1, \App\Models\Migration\MigrationAttribution::where('legacy_username', 'Vimes')->where('legacy_source', 'forum')->count());

            // Re-runs skip everything (legacy id dedup).
            foreach ([$threads, $posts] as $mapping) {
                $this->actingAs($this->admin, 'sanctum')
                    ->postJson("/api/admin/migrations/mappings/{$mapping->id}/run")
                    ->assertStatus(200);
            }
            $this->assertSame(1, \App\Models\Forum\ForumThread::count());
            $this->assertSame(1, \App\Models\Forum\ForumPost::count());

            // Assigning the legacy poster moves ownership AND retires the
            // placeholder byline — the registered account shows from then on.
            $vimes = User::factory()->create(['username' => 'realvimes']);
            $this->actingAs($this->admin, 'sanctum')
                ->postJson('/api/admin/migrations/legacy-users/assign', [
                    'legacy_username' => 'Vimes',
                    'legacy_source' => 'forum',
                    'user' => 'realvimes',
                ])
                ->assertStatus(200);

            $post = $post->fresh();
            $this->assertSame($vimes->id, $post->user_id);
            $this->assertSame('realvimes', $post->display_author);
            $this->assertNull($post->meta['legacy_author'] ?? null);
            // The thread (posted by Laiza) keeps its placeholder.
            $this->assertSame('Laiza', $thread->fresh()->display_author);

            // Archive the imported forum under an admin-chosen category:
            // the top-level container moves, the hierarchy underneath stays,
            // and the imported threads get locked.
            $this->actingAs($this->admin, 'sanctum')
                ->postJson('/api/admin/migrations/forum/archive', [
                    'category' => 'Altes Forum',
                    'lock_threads' => true,
                ])
                ->assertStatus(200)
                ->assertJsonPath('locked_threads', 1);

            $archiveTax = \App\Models\Tag\Taxonomy::where('taxonomy', 'forum_cat')
                ->whereHas('term', fn ($q) => $q->whereTranslation('title', 'Altes Forum'))->firstOrFail();
            $this->assertSame($archiveTax->id, $parentTax->fresh()->parent_id);
            $this->assertSame($parentTax->id, $taverneTax->fresh()->parent_id); // hierarchy preserved
            $this->assertTrue($thread->fresh()->is_locked);
        } finally {
            @unlink($dbPath);
        }
    }

    /**
     * Order matters for imports (posts need their threads, images their
     * collections), so every target declares which step it belongs to and
     * what has to exist first.
     */
    public function test_targets_declare_their_step_and_dependencies(): void
    {
        $targets = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/migrations/targets')
            ->assertStatus(200)
            ->json('targets');

        $byKey = collect($targets)->keyBy('key');

        // The existing payload is untouched.
        $this->assertSame('Users', $byKey['users']['label']);
        $this->assertNotEmpty($byKey['users']['description']);
        $this->assertContains('username', array_column($byKey['users']['fields'], 'key'));

        // Accounts and the legacy roster come first, content after it.
        $this->assertSame(1, $byKey['users']['step']);
        $this->assertSame([], $byKey['users']['requires']);
        $this->assertSame(1, $byKey['legacy_users']['step']);
        $this->assertSame(2, $byKey['events']['step']);
        $this->assertSame(2, $byKey['forum_categories']['step']);
        $this->assertSame(2, $byKey['gallery_collections']['step']);
        $this->assertSame(2, $byKey['wiki_terms']['step']);

        // The real dependency chain.
        $this->assertSame(3, $byKey['gallery_images']['step']);
        $this->assertSame(['gallery_collections'], $byKey['gallery_images']['requires']);
        $this->assertSame(3, $byKey['wiki_pages']['step']);
        $this->assertSame(['wiki_terms'], $byKey['wiki_pages']['requires']);
        $this->assertSame(3, $byKey['forum_threads']['step']);
        $this->assertSame(['forum_categories'], $byKey['forum_threads']['requires']);
        $this->assertSame(4, $byKey['forum_posts']['step']);
        $this->assertSame(['forum_threads'], $byKey['forum_posts']['requires']);

        // Nothing may depend on something that runs later (or not at all).
        foreach ($targets as $target) {
            $this->assertIsInt($target['step'], "{$target['key']} has no step");
            foreach ($target['requires'] as $required) {
                $this->assertTrue($byKey->has($required), "{$target['key']} requires unknown target {$required}");
                $this->assertLessThan(
                    $target['step'],
                    $byKey[$required]['step'],
                    "{$target['key']} requires {$required}, which does not run earlier"
                );
            }
        }

        // The gotchas that cost a re-import are spelled out.
        $this->assertNotEmpty($byKey['wiki_pages']['hint']);
        $this->assertNotEmpty($byKey['gallery_images']['hint']);
        $this->assertStringContainsString('migration:run-mapping', $byKey['forum_posts']['hint']);
    }

    /**
     * The mapping listing carries the newest run of each mapping, so the
     * dashboard can show what already imported.
     */
    public function test_mappings_expose_their_last_run(): void
    {
        $source = $this->createSource();
        $mapping = $this->createEventsMapping($source);
        MigrationMapping::create([
            'migration_source_id' => $source->id,
            'name' => 'Untouched mapping',
            'target' => 'events',
            'source_table' => 'treffen',
            'field_map' => ['title' => ['source' => 'location']],
        ]);

        $listing = fn () => collect($this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/migrations/mappings')
            ->assertStatus(200)
            ->json())->keyBy('name');

        $rows = $listing();
        // Existing fields stay intact; nothing ran yet.
        $this->assertSame('events', $rows['Legacy events']['target']);
        $this->assertSame('Legacy DB', $rows['Legacy events']['source']['name']);
        $this->assertNull($rows['Legacy events']['last_run']);

        // An earlier run shows up…
        MigrationLog::create([
            'batch_id' => 'old-batch',
            'migration_key' => GenericImportJob::migrationKeyFor($mapping->id),
            'migration_name' => $mapping->name,
            'status' => 'failed',
        ]);
        $this->assertSame('failed', $listing()['Legacy events']['last_run']['status']);

        // …and the newest one wins.
        $batchId = $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/admin/migrations/mappings/{$mapping->id}/run")
            ->assertStatus(200)
            ->json('batchId');

        $rows = $listing();
        $lastRun = $rows['Legacy events']['last_run'];
        $this->assertSame('completed', $lastRun['status']);
        $this->assertSame($batchId, $lastRun['batch_id']);
        $this->assertSame(3, $lastRun['total_items']);
        $this->assertSame(2, $lastRun['processed_items']); // the broken row only counts as an error
        $this->assertSame(1, $lastRun['error_count']);
        $this->assertNotNull($lastRun['started_at']);
        $this->assertNotNull($lastRun['completed_at']);
        // The row chip needs a heartbeat to tell a slow run from a dead one.
        $this->assertNotNull($lastRun['updated_at']);

        // Runs belong to one mapping only.
        $this->assertNull($rows['Untouched mapping']['last_run']);
    }

    public function test_dashboard_index_orders_post_steps_and_reports_imports(): void
    {
        $response = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/migrations')
            ->assertStatus(200)
            ->json();

        // The post-import steps are numbered in the order they should run.
        $this->assertSame(['linkGallery', 'wikiLinking', 'wikiTermsLinking'], array_column($response['migrations'], 'key'));
        $this->assertSame([1, 2, 3], array_column($response['migrations'], 'order'));
        $this->assertSame('Link Gallery to Events', $response['migrations'][0]['name']);
        $this->assertSame('post', $response['migrations'][0]['group']);
        $this->assertNotEmpty($response['migrations'][0]['description']);
        $this->assertSame('post', $response['groups'][0]['key']);
        $this->assertSame([], $response['activeBatches']);

        // Nothing imported yet — running the post steps now would be a no-op.
        $this->assertFalse($response['imports_run']);

        $mapping = $this->createEventsMapping($this->createSource());
        $log = MigrationLog::create([
            'batch_id' => (string) Str::uuid(),
            'migration_key' => GenericImportJob::migrationKeyFor($mapping->id),
            'migration_name' => $mapping->name,
            'status' => 'running',
        ]);

        // An import still in flight does not count…
        $this->assertFalse(
            $this->actingAs($this->admin, 'sanctum')->getJson('/api/admin/migrations')->json('imports_run')
        );

        // …a finished one does.
        $log->markCompleted();
        $this->assertTrue(
            $this->actingAs($this->admin, 'sanctum')->getJson('/api/admin/migrations')->json('imports_run')
        );
    }

    /**
     * An import runs in the background, so the screen has to be able to find
     * it again after a reload: the dashboard restores the newest active batch
     * and then watches the log's heartbeat to tell a slow run from a dead one.
     */
    public function test_a_running_import_is_reported_so_the_page_can_pick_it_up_again(): void
    {
        $mapping = $this->createEventsMapping($this->createSource());

        $log = fn (string $status) => MigrationLog::create([
            'batch_id'       => (string) Str::uuid(),
            'migration_key'  => GenericImportJob::migrationKeyFor($mapping->id),
            'migration_name' => $mapping->name,
            'status'         => $status,
        ]);

        $done   = $log('completed');
        $older  = $log('running');
        $newer  = $log('pending');

        $index = $this->actingAs($this->admin, 'sanctum')->getJson('/api/admin/migrations')->json();

        // Newest first: the page follows activeBatches[0] after a reload, and
        // a batch that already finished is not something to follow at all.
        $this->assertSame([$newer->batch_id, $older->batch_id], $index['activeBatches']);
        $this->assertNotContains($done->batch_id, $index['activeBatches']);

        $older->markRunning(10);
        $older->incrementProgress('Town Hall');

        $status = fn () => $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/migrations/status/' . $older->batch_id)
            ->assertOk()
            ->json();

        $first = $status();
        $this->assertSame('running', $first['status']);
        $this->assertSame(1, $first['migrations'][0]['processed']);
        $this->assertNotNull($first['migrations'][0]['updatedAt']);
        $this->assertNotNull($first['lastUpdateAt']);

        // The heartbeat has to move while rows come in — a frozen one is how
        // the UI spots a run whose process is gone.
        $this->travel(2)->minutes();
        $older->incrementProgress('Old Docks');

        $this->assertNotSame($first['lastUpdateAt'], $status()['lastUpdateAt']);
    }

    /**
     * With the sync queue driver an import runs inside the request that starts
     * it, so that request does not answer until the import is over — and its
     * batch id comes with the answer. The log row is written before the job is
     * handed over, though, so this endpoint can name the batch while the
     * starting request is still open. That is what lets the screen report an
     * import from the moment its button is pressed.
     */
    public function test_the_active_endpoint_names_a_batch_before_its_run_is_over(): void
    {
        $mapping = $this->createEventsMapping($this->createSource());

        $log = fn (string $status) => MigrationLog::create([
            'batch_id'       => (string) Str::uuid(),
            'migration_key'  => GenericImportJob::migrationKeyFor($mapping->id),
            'migration_name' => $mapping->name,
            'status'         => $status,
        ]);

        $done    = $log('completed');
        $older   = $log('running');
        // A row is created as pending before its job is dispatched.
        $queued  = $log('pending');

        $active = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/migrations/active')
            ->assertOk()
            ->json('batches');

        // Newest first, so the box that is still waiting for an id takes the
        // batch that was just created rather than one already being watched.
        $this->assertSame([$queued->batch_id, $older->batch_id], $active);
        $this->assertNotContains($done->batch_id, $active);
    }

    /**
     * Whether an import ties up the request that starts it is something the
     * screen says out loud: it is what makes a long import look hung.
     */
    public function test_the_overview_reports_whether_imports_run_in_the_request(): void
    {
        config(['queue.default' => 'sync']);
        $this->assertTrue(
            $this->actingAs($this->admin, 'sanctum')->getJson('/api/admin/migrations')->json('queue_sync')
        );

        config(['queue.default' => 'database']);
        $this->assertFalse(
            $this->actingAs($this->admin, 'sanctum')->getJson('/api/admin/migrations')->json('queue_sync')
        );
    }

    /**
     * The history list feeds "Recent Batches". It reported every finished batch
     * as still running, because MySQL returns COUNT() as an int and SUM() as a
     * string and the status check compared the two strictly. Sqlite returns both
     * as ints, which is why the tests never saw it — so this test pins the cast
     * and the types, not just the label.
     */
    public function test_history_names_each_batch_and_reports_finished_ones_as_completed(): void
    {
        $mapping = $this->createEventsMapping($this->createSource());

        $log = fn (string $batchId) => MigrationLog::create([
            'batch_id'       => $batchId,
            'migration_key'  => GenericImportJob::migrationKeyFor($mapping->id),
            'migration_name' => $mapping->name,
            'status'         => 'running',
        ]);

        $log((string) Str::uuid())->markCompleted();

        $batch = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/migrations/history')
            ->assertOk()
            ->json('batches.0');

        $this->assertSame('completed', $batch['status']);
        $this->assertSame(1, $batch['completed'], 'counts come back as integers, whatever the driver returns');
        $this->assertSame(1, $batch['totalMigrations']);

        // The list says what ran, rather than only how many things ran.
        $this->assertSame([$mapping->name], $batch['names']);

        // A batch still in flight keeps saying so. Both batches are created
        // within the same second, so their order in the list is not decided:
        // find this one by its id rather than by position.
        $runningBatchId = (string) Str::uuid();
        $log($runningBatchId);

        $running = collect($this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/migrations/history')
            ->assertOk()
            ->json('batches'))
            ->firstWhere('batchId', $runningBatchId);

        $this->assertSame('running', $running['status']);
        $this->assertSame(0, $running['completed']);
    }

    /**
     * Old sites arrive with their whole user table, spam registrations and
     * bots included. Those can be cleared out, but an identity that imported
     * content is credited to is kept unless it is deleted deliberately: losing
     * its attributions would leave that content unassignable.
     */
    public function test_legacy_users_can_be_deleted_without_touching_their_content(): void
    {
        MigrationLegacyUser::create(['legacy_source' => 'forum', 'username' => 'SpamBot', 'email' => 'bot@example.com']);
        MigrationLegacyUser::create(['legacy_source' => 'wiki', 'username' => 'Vimes']);

        MigrationAttribution::create([
            'attributable_type' => Wiki::class,
            'attributable_id'   => 4242,
            'legacy_source'     => 'wiki',
            'legacy_username'   => 'Vimes',
        ]);

        $delete = fn (array $payload) => $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/admin/migrations/legacy-users/delete', $payload)
            ->assertOk()
            ->json();

        // Both at once: the bot goes, the author is kept and reported back.
        $result = $delete(['users' => [
            ['legacy_source' => 'forum', 'legacy_username' => 'SpamBot'],
            ['legacy_source' => 'wiki', 'legacy_username' => 'Vimes'],
        ]]);

        $this->assertSame(1, $result['removed']);
        $this->assertSame(['Vimes'], $result['skipped']);
        $this->assertSame(0, $result['attributions_deleted']);

        $this->assertFalse(MigrationLegacyUser::where('username', 'SpamBot')->exists());
        $this->assertTrue(MigrationLegacyUser::where('username', 'Vimes')->exists());
        $this->assertSame(1, MigrationAttribution::where('legacy_username', 'Vimes')->count());

        // Asked for explicitly, the credited one goes too, attributions and all.
        $result = $delete([
            'users'        => [['legacy_source' => 'wiki', 'legacy_username' => 'Vimes']],
            'with_content' => true,
        ]);

        $this->assertSame(1, $result['removed']);
        $this->assertSame(1, $result['attributions_deleted']);
        $this->assertSame([], $result['skipped']);
        $this->assertFalse(MigrationLegacyUser::where('username', 'Vimes')->exists());
        $this->assertSame(0, MigrationAttribution::where('legacy_username', 'Vimes')->count());
    }

    public function test_deleting_legacy_users_is_scoped_to_one_legacy_system(): void
    {
        MigrationLegacyUser::create(['legacy_source' => 'wiki', 'username' => 'Vimes']);
        MigrationLegacyUser::create(['legacy_source' => 'forum', 'username' => 'Vimes']);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/admin/migrations/legacy-users/delete', [
                'users' => [['legacy_source' => 'wiki', 'legacy_username' => 'Vimes']],
            ])
            ->assertOk()
            ->assertJsonPath('removed', 1);

        // The same name in another system is a different person.
        $this->assertFalse(MigrationLegacyUser::where('legacy_source', 'wiki')->where('username', 'Vimes')->exists());
        $this->assertTrue(MigrationLegacyUser::where('legacy_source', 'forum')->where('username', 'Vimes')->exists());
    }

    public function test_non_admins_cannot_use_the_tool(): void
    {
        $source = $this->createSource();

        $this->actingAs(User::factory()->create(), 'sanctum')
            ->getJson('/api/admin/migrations/sources')
            ->assertStatus(403);

        $this->actingAs(User::factory()->create(), 'sanctum')
            ->postJson("/api/admin/migrations/sources/{$source->id}/test")
            ->assertStatus(403);
    }
}
