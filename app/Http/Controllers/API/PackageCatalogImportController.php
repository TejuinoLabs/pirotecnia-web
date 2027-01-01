<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\Packages\PackageCatalogImport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class PackageCatalogImportController extends Controller
{
    public function page(Request $request, PackageCatalogImport $service)
    {
        $service->authorize($request->user());

        return view('panel.settings.packages.import-catalog');
    }

    public function upload(Request $request, PackageCatalogImport $service)
    {
        $v = $request->validate(['document' => 'required|file|mimes:pdf|max:5120', 'request_id' => 'required|uuid']);

        return $this->result($service->upload($request->user(), $v['document'], $v['request_id']));
    }

    public function show(Request $request, string $import, PackageCatalogImport $service)
    {
        return $this->result($service->show($request->user(), $import));
    }

    public function confirm(Request $request, string $import, PackageCatalogImport $service)
    {
        return $this->result($service->confirm($request->user(), $import, $request->all()));
    }

    public function landing(Request $request, string $import, PackageCatalogImport $service)
    {
        return $this->result($service->landing($request->user(), $import, $request->all()));
    }

    public function cover(Request $request, string $import, PackageCatalogImport $service)
    {
        $row = $service->owned($request->user(), $import);
        abort_unless($row->cover_path && Storage::disk('local')->exists($row->cover_path), 404);

        return response()->file(Storage::disk('local')->path($row->cover_path), ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; sandbox"]);
    }

    private function result(array $data)
    {
        return response()->json(['data' => $data])->header('Cache-Control', 'private, no-store');
    }
}
