<?php

namespace App\Http\Controllers\Website;

use App\Http\Controllers\Controller;
use App\Models\WebsiteContent;
use App\Services\Website\PublicWebsiteService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class PublicWebsiteController extends Controller
{
    public function galleryContent(WebsiteContent $content, PublicWebsiteService $website)
    {
        $entry = collect($website->published()['entries']['gallery'])->firstWhere('id', $content->id);
        abort_unless($entry && (! empty($entry['media_url']) || ! empty($entry['external_video'])), 404);

        return response()->json(['event' => app(\App\Services\Website\HomePresentation::class)->galleryContent($entry)])->header('Cache-Control', 'no-store');
    }

    public function media(WebsiteContent $content, PublicWebsiteService $website, Request $request)
    {
        $content = $website->publishedRecord($content);
        abort_unless($content && $website->mediaUrl($content), 404);
        abort_if($request->has('v') && (! is_string($request->query('v')) || $request->query('v') !== (string) $content->published_version_id), 404);

        $path = $content->media_path;
        if ($request->has('w')) {
            abort_unless($content->media_mime === 'image/webp' && in_array($request->query('w'), ['640', '1280'], true), 404);
            $path = str_replace('.webp', '-'.$request->query('w').'.webp', $path);
            abort_unless(Storage::disk('local')->exists($path), 404);
        }

        return response()->file(Storage::disk('local')->path($path), [
            'Content-Type' => $content->media_mime,
            'Cache-Control' => 'public, max-age=0, must-revalidate',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
