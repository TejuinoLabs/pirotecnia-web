<?php

namespace Tests\Feature\Shows;

use App\Jobs\Shows\RenderEffectExport;
use App\Models\EffectExport;
use App\Models\ProductVisualEffect;
use App\Models\Role;
use App\Models\User;
use App\Services\Shows\Effects\EffectDefinition;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class EffectBuilderTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private string $url = '/panel/show-designer/api';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $role = Role::create(['name' => 'admin']);
        $this->actor = User::factory()->create(['role_id' => $role->id, 'phone' => '3125550641']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        $this->actingAs($this->actor, 'web');
    }

    private function body(string $kind = 'procedural'): array
    {
        $catalog = EffectDefinition::catalog();

        return ['request_id' => (string) Str::uuid(), 'name' => 'Recurso artístico', 'description' => 'QA', 'kind' => $kind, 'category' => 'genericos', 'product_id' => null, 'anchor_x' => .5, 'anchor_y' => 1, 'default_scale' => 1, 'active' => true,
            'config' => $kind === 'synth' ? $catalog['sound_defaults'] : $catalog['visual_defaults']];
    }

    public function test_versioned_procedural_resources_preserve_historical_instances_and_retry_safely(): void
    {
        $input = $this->body();
        $effect = $this->postJson($this->url.'/effect-builder', $input)->assertCreated()->json('data');
        $this->postJson($this->url.'/effect-builder', $input)->assertCreated()->assertJsonPath('data.id', $effect['id']);
        $version = $input;
        $version['request_id'] = (string) Str::uuid();
        $version['base_version'] = 1;
        $version['config']['primary_color'] = '#112233';
        $next = $this->postJson($this->url.'/effects/'.$effect['id'].'/versions', $version)->assertCreated()->assertJsonPath('data.version', 2)->json('data');
        $this->assertSame('#ffd36b', ProductVisualEffect::find($effect['id'])->definition['primary_color']);
        $this->assertDatabaseHas('product_visual_effects', ['id' => $effect['id'], 'superseded_by' => $next['id']]);
        $this->getJson($this->url.'/effects')->assertOk()->assertJsonCount(1, 'data.data');
        $this->getJson($this->url.'/effects/'.$effect['id'])->assertOk()->assertJsonPath('data.definition.primary_color', '#ffd36b');
        $this->postJson($this->url.'/effects/'.$effect['id'].'/versions', $version)->assertCreated()->assertJsonPath('data.id', $next['id']);
        $version['request_id'] = (string) Str::uuid();
        $this->postJson($this->url.'/effects/'.$effect['id'].'/versions', $version)->assertConflict();
        $clone = $this->postJson($this->url.'/effects/'.$next['id'].'/duplicate', ['request_id' => (string) Str::uuid()])->assertCreated()->json('data');
        $this->assertNotSame($clone['family_uuid'], $next['family_uuid']);
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertDatabaseCount('show_design_items', 0);
    }

    public function test_presets_and_configuration_bounds_are_enforced_and_compositions_pin_versions(): void
    {
        $this->getJson($this->url.'/effect-presets')->assertOk()->assertJsonCount(16, 'data.visual_presets')->assertJsonCount(8, 'data.sound_presets');
        $invalid = $this->body();
        $invalid['config']['particle_count'] = 100000;
        $this->postJson($this->url.'/effect-builder', $invalid)->assertUnprocessable();
        $sound = $this->postJson($this->url.'/effect-builder', $this->body('synth'))->assertCreated()->json('data');
        $body = $this->body('composition');
        unset($body['config']);
        $body['layers'] = [['id' => (string) Str::uuid(), 'resource_id' => $sound['id'], 'start_ms' => 300, 'duration_ms' => 1400, 'gain' => .6, 'muted' => false, 'active' => true, 'loop' => false, 'x' => .5, 'y' => 1, 'scale' => 1, 'rotation' => 0, 'opacity' => 1]];
        $composition = $this->postJson($this->url.'/effect-builder', $body)->assertCreated()->assertJsonPath('data.duration_ms', 1700)->json('data');
        $this->assertSame($sound['id'], $composition['layers'][0]['resource_id']);
        $this->putJson($this->url.'/effects/'.$sound['id'].'/active', ['active' => false])->assertOk();
        $body['request_id'] = (string) Str::uuid();
        $this->postJson($this->url.'/effect-builder', $body)->assertUnprocessable();
        $this->getJson($this->url.'/effects/'.$composition['id'])->assertOk()->assertJsonPath('data.layers.0.resource_id', $sound['id']);
    }

    public function test_audio_import_is_private_bounded_and_edited_non_destructively(): void
    {
        $data = str_repeat(pack('v', 2000), 4410);
        $wav = 'RIFF'.pack('V', 36 + strlen($data)).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 22050, 44100, 2, 16).'data'.pack('V', strlen($data)).$data;
        $path = tempnam(sys_get_temp_dir(), 'psr-audio-');
        file_put_contents($path, $wav);
        try {
            $body = $this->body('audio');
            unset($body['config']);
            $body['media'] = new UploadedFile($path, 'test.wav', 'audio/wav', null, true);
            $effect = $this->post($this->url.'/effect-builder', $body, ['Accept' => 'application/json'])->assertCreated()->json('data');
            $this->assertSame(200, $effect['source_duration_ms']);
            $this->assertCount(256, $effect['waveform']);
            $this->get($effect['audio_url'])->assertOk()->assertHeader('Content-Type', 'audio/wav');
            $original = DB::table('effect_media_files')->where('effect_id', $effect['id'])->where('role', 'original')->value('sha256');
            $edited = $this->body('audio');
            unset($edited['config']);
            $edited['base_version'] = 1;
            $edited['edits'] = ['trim_start_ms' => 20, 'trim_end_ms' => 180, 'speed' => 2, 'gain' => .5];
            $next = $this->postJson($this->url.'/effects/'.$effect['id'].'/versions', $edited)->assertCreated()->assertJsonPath('data.duration_ms', 80)->json('data');
            $this->assertDatabaseHas('effect_media_files', ['effect_id' => $next['id'], 'role' => 'original', 'sha256' => $original]);
            $bad = $this->body('audio');
            unset($bad['config']);
            $bad['media'] = UploadedFile::fake()->createWithContent('fake.wav', '<not-audio>');
            $this->post($this->url.'/effect-builder', $bad, ['Accept' => 'application/json'])->assertUnprocessable();
        } finally {
            unlink($path);
        }
    }

    public function test_export_queue_validates_archive_and_preserves_transparent_png_frames(): void
    {
        Bus::fake([RenderEffectExport::class]);
        $effect = $this->postJson($this->url.'/effect-builder', $this->body())->assertCreated()->json('data');
        $image = imagecreatetruecolor(128, 128);
        imagealphablending($image, false);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        imagesavealpha($image, true);
        ob_start();
        imagepng($image);
        $png = ob_get_clean();
        imagedestroy($image);
        $path = tempnam(sys_get_temp_dir(), 'psr-frames-');
        $zip = new \ZipArchive;
        $zip->open($path, \ZipArchive::OVERWRITE);
        $zip->addFromString('frame-0000.png', $png);
        $zip->close();
        try {
            $input = ['request_id' => (string) Str::uuid(), 'format' => 'png', 'options' => json_encode(['width' => 128, 'height' => 128, 'fps' => 5, 'duration_ms' => 200, 'transparent' => true, 'pixel_scale' => 1]), 'file' => new UploadedFile($path, 'frames.zip', 'application/zip', null, true)];
            $export = $this->post($this->url.'/effects/'.$effect['id'].'/exports', $input, ['Accept' => 'application/json'])->assertAccepted()->assertJsonPath('data.status', 'queued')->json('data');
            Bus::assertDispatched(RenderEffectExport::class);
            (new RenderEffectExport($export['id']))->handle();
            $state = EffectExport::find($export['id']);
            $this->assertSame('ready', $state->status);
            $this->getJson($this->url.'/exports/'.$state->id)->assertOk()->assertJsonPath('data.progress', 100);
            $this->get(route('shows.export.download', $state))->assertOk();
            $input['request_id'] = (string) Str::uuid();
            $input['options'] = json_encode(['width' => 512, 'height' => 512, 'fps' => 30, 'duration_ms' => 60000, 'transparent' => true, 'pixel_scale' => 1]);
            $this->post($this->url.'/effects/'.$effect['id'].'/exports', $input, ['Accept' => 'application/json'])->assertUnprocessable();
        } finally {
            unlink($path);
        }
    }

    public function test_mp3_and_ogg_imports_are_decoded_to_private_pcm_without_external_sources(): void
    {
        $samples = str_repeat(pack('v', 1000), 4410);
        $wav = 'RIFF'.pack('V', 36 + strlen($samples)).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 22050, 44100, 2, 16).'data'.pack('V', strlen($samples)).$samples;
        $source = tempnam(sys_get_temp_dir(), 'psr-audio-formats-');
        file_put_contents($source, $wav);
        try {
            foreach (['mp3' => 'libmp3lame', 'ogg' => 'libopus'] as $extension => $codec) {
                $path = $source.'.'.$extension;
                try {
                    $process = new \Symfony\Component\Process\Process([app(\App\Services\Shows\Effects\EffectMedia::class)->binary('ffmpeg'), '-v', 'error', '-nostdin', '-i', $source, '-c:a', $codec, '-ar', '48000', '-y', $path]);
                    $process->setTimeout(12);
                    $this->assertSame(0, $process->run(), 'Synthetic audio encoding must be available.');
                    $body = $this->body('audio');
                    unset($body['config']);
                    $body['media'] = new UploadedFile($path, 'synthetic.'.$extension, null, null, true);
                    $result = $this->post($this->url.'/effect-builder', $body, ['Accept' => 'application/json'])->assertCreated()->json('data');
                    $this->assertGreaterThan(0, $result['source_duration_ms']);
                    $this->get($result['audio_url'])->assertOk()->assertHeader('Content-Type', 'audio/wav');
                } finally {
                    if (is_file($path)) {
                        unlink($path);
                    }
                }
            }
        } finally {
            unlink($source);
        }
    }

    public function test_static_resources_and_gif_exports_keep_transparency_and_invalid_frames_report_failure(): void
    {
        Bus::fake([RenderEffectExport::class]);
        $body = $this->body('static');
        $body['config'] = ['duration_ms' => 1000];
        $image = imagecreatetruecolor(128, 128);
        imagealphablending($image, false);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        imagesavealpha($image, true);
        ob_start();
        imagepng($image);
        $png = ob_get_clean();
        imagedestroy($image);
        $body['media'] = UploadedFile::fake()->createWithContent('transparent.png', $png);
        $effect = $this->post($this->url.'/effect-builder', $body, ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.width', 128)->json('data');
        $this->get($effect['image_url'])->assertOk()->assertHeader('Content-Type', 'image/png');
        $path = tempnam(sys_get_temp_dir(), 'psr-gif-frames-');
        $zip = new \ZipArchive;
        $zip->open($path, \ZipArchive::OVERWRITE);
        $zip->addFromString('frame-0000.png', $png);
        $zip->close();
        try {
            $options = ['width' => 128, 'height' => 128, 'fps' => 5, 'duration_ms' => 200, 'transparent' => true, 'pixel_scale' => 1];
            $request = ['request_id' => (string) Str::uuid(), 'format' => 'gif', 'options' => json_encode($options), 'file' => new UploadedFile($path, 'frames.zip', 'application/zip', null, true)];
            $export = $this->post($this->url.'/effects/'.$effect['id'].'/exports', $request, ['Accept' => 'application/json'])->assertAccepted()->json('data');
            (new RenderEffectExport($export['id']))->handle();
            $ready = EffectExport::findOrFail($export['id']);
            $this->assertSame('ready', $ready->status);
            $gif = new \Imagick(Storage::disk('local')->path($ready->output_path));
            $this->assertSame(1, $gif->getNumberImages());
            $this->assertTrue($gif->getImageAlphaChannel());
            $gif->clear();
            $request['request_id'] = (string) Str::uuid();
            $options['width'] = 256;
            $request['options'] = json_encode($options);
            $invalid = $this->post($this->url.'/effects/'.$effect['id'].'/exports', $request, ['Accept' => 'application/json'])->assertAccepted()->json('data');
            (new RenderEffectExport($invalid['id']))->handle();
            $this->assertDatabaseHas('effect_exports', ['id' => $invalid['id'], 'status' => 'failed', 'error_code' => 'EXPORT_PROCESSING_FAILED']);
            $this->get(route('shows.export.download', $invalid['id']))->assertNotFound();
        } finally {
            unlink($path);
        }
    }

    public function test_numeric_configuration_is_canonical_and_graphical_peak_budget_checks_overlap(): void
    {
        $input = $this->body();
        foreach ($input['config'] as &$value) {
            if (is_int($value) || is_float($value)) {
                $value = (string) $value;
            }
        }
        unset($value);
        $input['config']['multicolor'] = '0';
        $input['config']['opacity'] = '0.75';
        $this->postJson($this->url.'/effect-builder', $input)->assertCreated()->assertJsonPath('data.definition.particle_count', 160)->assertJsonPath('data.definition.multicolor', false)->assertJsonPath('data.definition.opacity', .75);
        $heavy = $this->body();
        $heavy['config']['particle_count'] = 600;
        $heavy['config']['trail_length'] = 1;
        $effect = $this->postJson($this->url.'/effect-builder', $heavy)->assertCreated()->assertJsonPath('data.render_cost', 5400)->json('data');
        $design = $this->postJson($this->url.'/designs', ['request_id' => (string) Str::uuid(), 'name' => 'Presupuesto gráfico'])->assertCreated()->json('data');
        $doc = $design['document'];
        for ($i = 0; $i < 16; $i++) {
            $doc['items'][] = ['id' => (string) Str::uuid(), 'track_id' => $doc['tracks'][0]['id'], 'effect_id' => $effect['id'], 'name' => 'Capa '.$i, 'start_ms' => 0, 'duration_ms' => 1000, 'x' => .5, 'y' => .9, 'anchor_x' => .5, 'anchor_y' => 1, 'rotation' => 0, 'scale' => 1, 'opacity' => 1, 'z_index' => $i, 'visible' => true, 'locked' => false, 'flip_x' => false, 'group_id' => null];
        }
        $this->putJson($this->url.'/designs/'.$design['id'], ['request_id' => (string) Str::uuid(), 'expected_revision' => 1, 'document' => $doc])->assertUnprocessable();
        foreach ($doc['items'] as $i => &$item) {
            $item['start_ms'] = $i * 1000;
        }
        unset($item);
        $this->putJson($this->url.'/designs/'.$design['id'], ['request_id' => (string) Str::uuid(), 'expected_revision' => 1, 'document' => $doc])->assertOk()->assertJsonPath('data.revision', 2);
    }

    public function test_viewer_cannot_construct_archive_or_export_and_favorites_are_user_scoped(): void
    {
        $effect = $this->postJson($this->url.'/effect-builder', $this->body())->assertCreated()->json('data');
        $this->putJson($this->url.'/effects/'.$effect['id'].'/favorite', ['favorite' => true])->assertOk();
        $this->getJson($this->url.'/effects?favorites=1')->assertOk()->assertJsonCount(1, 'data.data');
        $role = Role::create(['name' => 'effect_viewer', 'permissions_configured' => true]);
        DB::table('role_permissions')->insert(['role_id' => $role->id, 'permission' => 'shows.view']);
        $viewer = User::factory()->create(['role_id' => $role->id, 'phone' => '3125550642']);
        $this->actingAs($viewer, 'web');
        $this->getJson($this->url.'/effects?favorites=1')->assertOk()->assertJsonCount(0, 'data.data');
        $this->postJson($this->url.'/effect-builder', $this->body())->assertForbidden();
        $this->putJson($this->url.'/effects/'.$effect['id'].'/active', ['active' => false])->assertForbidden();
        $this->getJson($this->url.'/effects/'.$effect['id'])->assertOk();
    }
}
