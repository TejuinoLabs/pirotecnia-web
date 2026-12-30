<?php

namespace App\Http\Controllers\Website;

use App\Http\Controllers\Controller;
use App\Models\WebsiteMediaAsset;
use App\Services\Website\WebsiteMediaLibrary;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class WebsiteMediaController extends Controller
{
    public function index(Request $r, WebsiteMediaLibrary $library)
    {
        $library->authorize($r->user());
        abort_unless($library->available(), 503, 'La biblioteca está en actualización.');
        if ($r->expectsJson()) {
            return response()->json(['data' => $library->search($r->user(), $r->query())])->header('Cache-Control', 'private, no-store');
        }

        return response()->view('panel.website.manager.library', ['assets' => $library->search($r->user(), $r->query()), 'section' => 'library'])->header('Cache-Control', 'private, no-store');
    }

    public function discover(Request $r, WebsiteMediaLibrary $library)
    {
        $library->discover($r->user());
        $library->discoverCommercial($r->user());

        return back()->with('status', 'Archivos existentes incorporados sin copiar ni publicar contenido. Revisa sus derechos antes de reutilizarlos.');
    }

    public function store(Request $r, WebsiteMediaLibrary $library)
    {
        $library->authorize($r->user());
        $r->validate(['file' => 'nullable|file']);
        $a = $library->save($r->user(), $r->all(), $r->file('file'));

        return response()->json(['data' => $library->project($a)], 201)->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $r, WebsiteMediaAsset $asset, WebsiteMediaLibrary $library)
    {
        $library->authorize($r->user());

        return response()->json(['data' => $library->project($asset), 'uses' => $library->uses($asset)])->header('Cache-Control', 'private, no-store');
    }

    public function file(Request $r, WebsiteMediaAsset $asset, WebsiteMediaLibrary $library)
    {
        $library->authorize($r->user());
        abort_unless($asset->path && Storage::disk('local')->exists($asset->path), 404);

        return response()->file(Storage::disk('local')->path($asset->path), ['Content-Type' => $asset->mime, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'X-Robots-Tag' => 'noindex, nofollow']);
    }

    public function archive(Request $r, WebsiteMediaAsset $asset, WebsiteMediaLibrary $library)
    {
        $v = $r->validate(['revision' => 'required|integer|min:1']);
        $library->archive($r->user(), $asset, $v['revision']);

        return response()->json(['message' => 'Recurso retirado de la biblioteca.']);
    }
}
