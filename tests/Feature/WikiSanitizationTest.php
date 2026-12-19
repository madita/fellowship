<?php

namespace Tests\Feature;

use App\Models\Page;
use App\Models\User;
use App\Models\Wiki;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Wiki pages come from the full TipTap editor, so they are cleaned with the
 * "sandbox" purifier config, like forum posts and statuses.
 *
 * Before that they went through strip_tags() with a list of tag names, which
 * judged a tag and never its attributes: everything on an allowed tag went
 * through untouched, and a tag missing from the list was dropped while the
 * text inside it stayed. A footnote marker is exactly that case — it came
 * back from the database as a bare number with the note gone — and the edit
 * path cleaned nothing whatsoever.
 */
class WikiSanitizationTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected Page $page;

    protected Wiki $wiki;

    /** A marker as the editor writes it: the note travels in the attribute */
    protected string $withFootnote = '<p>Aachen was the seat of the court'
        .'<sup class="footnote-ref" data-footnote="Founded <em>808</em>" data-footnote-index="1">1</sup>'
        .' for much of the reign.</p>';

    protected function setUp(): void
    {
        parent::setUp();

        Role::create(['name' => 'admin', 'guard_name' => 'api', 'display_name' => 'Admin']);
        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');

        $this->page = Page::create([
            'title'   => 'Aachen',
            'content' => 'The first draft.',
            'slug'    => 'aachen',
            'user_id' => $this->admin->id,
            'type'    => 'wiki',
        ]);

        $this->wiki = Wiki::create([
            'title'         => 'Aachen',
            'slug'          => 'aachen',
            'wikiable_type' => Page::class,
            'wikiable_id'   => $this->page->id,
        ]);
    }

    /** The title is a translated column, so the page just written is the newest one */
    private function newestPage(): Page
    {
        return Page::orderByDesc('id')->firstOrFail();
    }

    /** The note is text inside an attribute, so its markup may arrive escaped */
    private function assertKeepsTheNote(string $content): void
    {
        $this->assertStringContainsString('<sup', $content, "The marker was dropped: {$content}");

        $this->assertTrue(
            str_contains($content, 'data-footnote="Founded <em>808</em>"')
            || str_contains($content, 'data-footnote="Founded &lt;em&gt;808&lt;/em&gt;"'),
            "The note was not kept: {$content}"
        );
    }

    public function test_a_new_page_keeps_the_note_its_markers_carry(): void
    {
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/wiki', [
                'title'   => 'Charlemagne',
                'content' => $this->withFootnote,
            ])
            ->assertSuccessful();

        $this->assertKeepsTheNote($this->newestPage()->content);
    }

    public function test_an_edit_keeps_the_note_its_markers_carry(): void
    {
        $this->actingAs($this->admin, 'sanctum')
            ->patchJson('/api/wiki/aachen', [
                'id'        => $this->page->id,
                'title'     => 'Aachen',
                'content'   => $this->withFootnote,
                'slug'      => 'aachen',
                'type'      => 'wiki',
                'parent_id' => 0,
            ])
            ->assertSuccessful();

        $this->assertKeepsTheNote($this->page->fresh()->content);
    }

    public function test_a_new_page_keeps_the_rest_of_what_the_toolbar_writes(): void
    {
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/wiki', [
                'title'   => 'Scriptorium',
                'content' => '<p>A page with everything on it.</p>'
                    .'<blockquote><p>Something quotable.</p></blockquote>'
                    .'<pre><code>const answer = 42;</code></pre>'
                    .'<table><tbody><tr><td>Cell one</td></tr></tbody></table>'
                    .'<p><s>struck</s> and <u>underlined</u> and <mark data-color="yellow">marked</mark></p>'
                    .'<hr>',
            ])
            ->assertSuccessful();

        $content = $this->newestPage()->content;

        foreach (['<blockquote', '<pre', '<table', '<s>', '<u>', '<mark', '<hr'] as $kept) {
            $this->assertStringContainsString($kept, $content, "{$kept} was stripped: {$content}");
        }
    }

    public function test_dangerous_markup_is_taken_out_of_a_new_page(): void
    {
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/wiki', [
                'title'   => 'Trouble',
                'content' => '<p>Harmless enough.</p>'
                    .'<script>alert(document.cookie)</script>'
                    .'<iframe src="https://evil.test"></iframe>'
                    .'<p onclick="alert(1)">Click me maybe</p>'
                    .'<a href="javascript:alert(1)">a link</a>',
            ])
            ->assertSuccessful();

        $content = $this->newestPage()->content;

        $this->assertStringNotContainsString('<script', $content);
        $this->assertStringNotContainsString('<iframe', $content);
        $this->assertStringNotContainsString('onclick', $content);
        $this->assertStringNotContainsString('javascript:', $content);
    }

    /** The edit path cleaned nothing before, which is worse than cleaning badly */
    public function test_dangerous_markup_is_taken_out_of_an_edit(): void
    {
        $this->actingAs($this->admin, 'sanctum')
            ->patchJson('/api/wiki/aachen', [
                'id'        => $this->page->id,
                'title'     => 'Aachen',
                'content'   => '<p>Still harmless.</p><script>alert(1)</script><p onclick="alert(1)">x</p>',
                'slug'      => 'aachen',
                'type'      => 'wiki',
                'parent_id' => 0,
            ])
            ->assertSuccessful();

        $content = $this->page->fresh()->content;

        $this->assertStringNotContainsString('<script', $content);
        $this->assertStringNotContainsString('onclick', $content);
    }
}
