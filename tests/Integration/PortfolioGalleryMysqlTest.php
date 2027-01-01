<?php

namespace Tests\Integration;

use App\Models\EventType;
use App\Models\Role;
use App\Models\User;
use App\Models\WebsitePortfolioEvent;
use App\Services\Website\Organizer\PortfolioGallery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\DisposableMysqlDatabase;
use Tests\TestCase;

class PortfolioGalleryMysqlTest extends TestCase
{
    public function test_public_filters_and_year_facets_work_in_strict_mysql(): void
    {
        if (getenv('PSR_RUN_MYSQL_TESTS') !== '1') {
            $this->markTestSkipped('Requires explicit local MySQL opt-in.');
        }
        $database = DisposableMysqlDatabase::create();
        try {
            $database->activate();
            $database->migrate();
            $role = Role::create(['name' => 'admin']);
            $actor = User::factory()->create(['role_id' => $role->id, 'phone' => '3120009102']);
            $type = EventType::forceCreate(['name' => 'Bodas', 'description' => 'Prueba']);
            $image = (string) Str::uuid();
            DB::table('admin_media')->insert(['id' => $image, 'path' => 'admin-media/synthetic.jpg', 'kind' => 'image', 'mime_type' => 'image/jpeg', 'size' => 100, 'created_by' => $actor->id, 'created_at' => now(), 'updated_at' => now()]);
            foreach (['published', 'hidden', 'draft'] as $status) {
                $post = WebsitePortfolioEvent::forceCreate(['title' => 'Prueba '.$status, 'slug' => 'prueba-'.$status, 'status' => $status, 'performed_on' => '2025-12-10', 'event_type_id' => $type->id, 'category' => 'Dorado', 'featured' => true, 'updated_by' => $actor->id]);
                $post->media()->create(['admin_media_id' => $image, 'is_public' => true, 'alt' => 'Prueba']);
                $post->media()->create(['video_url' => 'https://youtu.be/abcdefghijk', 'is_public' => true, 'alt' => 'Video']);
            }
            $data = app(PortfolioGallery::class)->listing(['year' => 2025, 'event_type_id' => $type->id, 'kind' => 'video', 'category' => 'Dorado', 'featured' => 1]);
            $this->assertSame(1, $data['events']->total());
            $this->assertSame('Prueba published', $data['events']->items()[0]['title']);
            $this->assertTrue($data['events']->items()[0]['has_video']);
            $this->assertSame(['2025'], $data['years']->map(fn ($year) => (string) $year)->all());
            $this->assertSame(['Dorado'], $data['categories']->all());
            $this->assertSame(1, $data['eventTypes']->count());
            $this->assertSame(3, WebsitePortfolioEvent::count());
        } finally {
            $database->drop();
        }
    }
}
