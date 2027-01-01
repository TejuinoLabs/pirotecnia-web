<?php

namespace Tests\Feature\Shows;

use App\Models\Event;
use App\Models\ProductVisualEffect;
use App\Models\Role;
use App\Models\User;
use App\Services\Shows\GifFrames;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class ShowDesignerTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private string $base = '/panel/show-designer/api';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $role = Role::create(['name' => 'admin']);
        $this->actor = User::factory()->create(['role_id' => $role->id, 'phone' => '3125550611']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        $this->actingAs($this->actor, 'web');
    }

    private function upload(string $file = 'Bomba_2_pulgadas_pixel.gif'): array
    {
        return $this->post($this->base.'/effects', ['request_id' => (string) Str::uuid(), 'name' => 'Efecto de prueba', 'category' => 'bombas', 'anchor_x' => .5, 'anchor_y' => 1, 'default_scale' => 1, 'animation' => new UploadedFile(resource_path('show-effects/'.$file), $file, 'image/gif', null, true)], ['Accept' => 'application/json'])->assertCreated()->json('data');
    }

    private function create(array $extra = []): array
    {
        return $this->postJson($this->base.'/designs', $extra + ['request_id' => (string) Str::uuid(), 'name' => 'Presentación artística'])->assertCreated()->json('data');
    }

    private function item(array $design, array $effect): array
    {
        return ['id' => (string) Str::uuid(), 'track_id' => $design['document']['tracks'][0]['id'], 'effect_id' => $effect['id'], 'name' => 'Instancia 1', 'start_ms' => 500, 'duration_ms' => 2400, 'x' => .3, 'y' => .8, 'anchor_x' => .5, 'anchor_y' => 1, 'rotation' => -25.5, 'scale' => 1.2, 'opacity' => .75, 'z_index' => 2, 'visible' => true, 'locked' => false, 'flip_x' => false, 'group_id' => null];
    }

    public function test_create_edit_recover_retry_and_reject_stale_revision_without_inventory_writes(): void
    {
        $effect = $this->upload();
        $request = ['request_id' => (string) Str::uuid(), 'name' => 'Coordinado'];
        $design = $this->create($request);
        $this->create($request);
        $this->assertDatabaseCount('show_designs', 1);
        $doc = $design['document'];
        $doc['items'] = [$this->item($design, $effect), array_replace($this->item($design, $effect), ['name' => 'Simultáneo', 'x' => .7])];
        $body = ['request_id' => (string) Str::uuid(), 'expected_revision' => 1, 'document' => $doc];
        $url = $this->base.'/designs/'.$design['id'];
        $this->putJson($url, $body)->assertOk()->assertJsonPath('data.revision', 2)->assertJsonPath('data.document.items.0.rotation', -25.5);
        $this->putJson($url, $body)->assertOk()->assertJsonPath('data.revision', 2);
        $this->getJson($url)->assertOk()->assertJsonCount(2, 'data.document.items');
        $body['request_id'] = (string) Str::uuid();
        $this->putJson($url, $body)->assertConflict();
        $this->assertDatabaseCount('show_design_versions', 2);
        foreach (['inventory_movements', 'requirement_allocations', 'event_physical_preparation_items', 'sales'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
    }

    public function test_viewer_cannot_change_designs_upload_resources_or_approve(): void
    {
        $design = $this->create();
        $role = Role::create(['name' => 'art_viewer', 'permissions_configured' => true]);
        DB::table('role_permissions')->insert(['role_id' => $role->id, 'permission' => 'shows.view']);
        $viewer = User::factory()->create(['role_id' => $role->id, 'phone' => '3125550612']);
        $this->actingAs($viewer, 'web');
        $this->getJson($this->base.'/designs/'.$design['id'])->assertOk()->assertJsonPath('data.can_edit', false);
        $this->putJson($this->base.'/designs/'.$design['id'], ['request_id' => (string) Str::uuid(), 'expected_revision' => 1, 'document' => $design['document']])->assertForbidden();
        $this->postJson($this->base.'/designs', ['request_id' => (string) Str::uuid(), 'name' => 'Sin permiso'])->assertForbidden();
        $this->postJson($this->base.'/starter-effects/bomba-2', ['request_id' => (string) Str::uuid()])->assertForbidden();
        DB::table('role_permissions')->insert(['role_id' => $role->id, 'permission' => 'shows.manage']);
        $doc = $design['document'];
        $doc['status'] = 'approved';
        $this->putJson($this->base.'/designs/'.$design['id'], ['request_id' => (string) Str::uuid(), 'expected_revision' => 1, 'document' => $doc])->assertForbidden();
        $this->assertDatabaseCount('show_design_versions', 1);
    }

    public function test_related_event_access_is_enforced_and_does_not_modify_the_event(): void
    {
        $event = Event::forceCreate(['date' => now()->toDateString(), 'event_date' => now()->addDay(), 'phone' => '3125550613', 'client_name' => 'Evento QA', 'event_address' => 'QA', 'status' => 'confirmed']);
        $before = (array) DB::table('events')->find($event->id);
        $design = $this->create(['event_id' => $event->id]);
        $role = Role::create(['name' => 'art_manager', 'permissions_configured' => true]);
        foreach (['shows.view', 'shows.manage'] as $permission) {
            DB::table('role_permissions')->insert(['role_id' => $role->id, 'permission' => $permission]);
        }
        $actor = User::factory()->create(['role_id' => $role->id, 'phone' => '3125550614']);
        $this->actingAs($actor, 'web');
        $this->getJson($this->base.'/designs/'.$design['id'])->assertForbidden();
        $this->getJson($this->base.'/designs')->assertOk()->assertJsonCount(0, 'data.designs.data');
        $this->postJson($this->base.'/designs', ['request_id' => (string) Str::uuid(), 'name' => 'Sin acceso', 'event_id' => $event->id])->assertForbidden();
        $this->assertSame($before, (array) DB::table('events')->find($event->id));
    }

    public function test_all_user_gifs_are_bounded_and_starter_installation_is_idempotent(): void
    {
        $catalog = json_decode(file_get_contents(resource_path('show-effects/catalog.json')), true);
        $this->assertCount(16, $catalog);
        foreach ($catalog as $key => $entry) {
            $id = (string) Str::uuid();
            $effect = $this->postJson($this->base.'/starter-effects/'.$key, ['request_id' => $id])->assertCreated()->json('data');
            $this->assertGreaterThan(0, $effect['frame_count']);
            $this->get($effect['thumbnail_url'])->assertOk()->assertHeader('Content-Type', 'image/png');
            $this->postJson($this->base.'/starter-effects/'.$key, ['request_id' => $id])->assertCreated()->assertJsonPath('data.id', $effect['id']);
        }
        $this->assertDatabaseCount('product_visual_effects', 16);
        $this->assertDatabaseHas('product_visual_effects', ['frame_count' => 535, 'category' => 'cakes']);
        $this->assertDatabaseCount('products', 0);
    }

    public function test_invalid_gif_and_oversized_logical_canvas_are_rejected_without_files_or_rows(): void
    {
        $bytes = file_get_contents(resource_path('show-effects/Bomba_2_pulgadas_pixel.gif'));
        $bad = substr_replace($bytes, pack('v', 65535), 6, 2);
        try {
            app(GifFrames::class)->inspect($bad);
            $this->fail('Expected bounds rejection.');
        } catch (\Illuminate\Validation\ValidationException) {
        }
        $file = UploadedFile::fake()->createWithContent('invalid.gif', 'GIF89a'.str_repeat('x', 50));
        $this->post($this->base.'/effects', ['request_id' => (string) Str::uuid(), 'name' => 'Inválido', 'category' => 'genericos', 'anchor_x' => .5, 'anchor_y' => 1, 'default_scale' => 1, 'animation' => $file], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->assertDatabaseCount('product_visual_effects', 0);
        $this->assertCount(0, Storage::disk('local')->allFiles());
    }

    public function test_duplicate_templates_and_history_restore_preserve_all_visual_properties(): void
    {
        $effect = $this->upload();
        $design = $this->create();
        $doc = $design['document'];
        $doc['items'] = [$this->item($design, $effect)];
        $url = $this->base.'/designs/'.$design['id'];
        $this->putJson($url, ['request_id' => (string) Str::uuid(), 'expected_revision' => 1, 'document' => $doc])->assertOk();
        $copy = $this->create(['source_id' => $design['id'], 'source_revision' => 2]);
        $this->assertNotSame($doc['tracks'][0]['id'], $copy['document']['tracks'][0]['id']);
        $this->assertNotSame($doc['items'][0]['id'], $copy['document']['items'][0]['id']);
        $this->assertSame(-25.5, $copy['document']['items'][0]['rotation']);
        $template = $this->postJson($this->base.'/templates', ['request_id' => (string) Str::uuid(), 'name' => 'Composición', 'document' => $doc])->assertCreated()->json('data');
        $from = $this->create(['template_id' => $template['id']]);
        $this->assertCount(1, $from['document']['items']);
        $this->assertSame($from['document']['tracks'][0]['id'], $from['document']['items'][0]['track_id']);
        $this->postJson($url.'/versions/1/restore', ['request_id' => (string) Str::uuid(), 'expected_revision' => 2])->assertOk()->assertJsonPath('data.revision', 3)->assertJsonCount(0, 'data.document.items');
        $this->assertDatabaseCount('show_design_versions', 5);
    }

    public function test_cross_design_tracks_timing_and_inactive_new_instances_are_rejected(): void
    {
        $effect = $this->upload();
        $first = $this->create();
        $second = $this->create();
        $doc = $second['document'];
        $doc['tracks'] = $first['document']['tracks'];
        $url = $this->base.'/designs/'.$second['id'];
        $this->putJson($url, ['request_id' => (string) Str::uuid(), 'expected_revision' => 1, 'document' => $doc])->assertConflict();
        $doc = $second['document'];
        $doc['items'] = [$this->item($second, $effect)];
        $doc['items'][0]['start_ms'] = 29999;
        $this->putJson($url, ['request_id' => (string) Str::uuid(), 'expected_revision' => 1, 'document' => $doc])->assertUnprocessable();
        $doc['items'][0]['start_ms'] = 0;
        ProductVisualEffect::find($effect['id'])->update(['active' => false]);
        $this->putJson($url, ['request_id' => (string) Str::uuid(), 'expected_revision' => 1, 'document' => $doc])->assertUnprocessable();
        $this->assertDatabaseCount('show_design_items', 0);
    }

    public function test_cropped_atlas_frames_match_the_original_transparent_gif_at_multiple_times(): void
    {
        $effect = $this->upload();
        $model = ProductVisualEffect::findOrFail($effect['id']);
        $original = new \Imagick(resource_path('show-effects/Bomba_2_pulgadas_pixel.gif'));
        $reference = $original->coalesceImages();
        $pixels = function (\Imagick $image): string {
            $copy = clone $image;
            $copy->setImagePage(0, 0, 0, 0);
            $copy->setImageBackgroundColor(new \ImagickPixel('#1e2832'));
            $flat = $copy->mergeImageLayers(\Imagick::LAYERMETHOD_FLATTEN);
            $data = $flat->exportImagePixels(0, 0, $flat->getImageWidth(), $flat->getImageHeight(), 'RGB', \Imagick::PIXEL_CHAR);
            $hash = hash('sha256', implode(',', $data));
            $flat->clear();
            $copy->clear();

            return $hash;
        };
        foreach ([0, 10, 20, 35] as $number) {
            $frame = $effect['frames'][$number];
            $atlas = new \Imagick(Storage::disk('local')->path($model->directory.'/atlas-'.$frame['atlas'].'.png'));
            $atlas->cropImage($frame['width'], $frame['height'], $frame['x'], $frame['y']);
            $atlas->setImagePage(0, 0, 0, 0);
            $rendered = new \Imagick;
            $rendered->newImage($effect['width'], $effect['height'], new \ImagickPixel('transparent'), 'png');
            $rendered->compositeImage($atlas, \Imagick::COMPOSITE_OVER, $frame['offset_x'], $frame['offset_y']);
            $reference->setIteratorIndex($number);
            $this->assertSame($pixels($reference->getImage()), $pixels($rendered), 'Frame '.$number.' preserves alpha, disposal and pixel positions.');
            $atlas->clear();
            $rendered->clear();
        }
        $reference->clear();
        $original->clear();
    }
}
