<?php

namespace App\Http\Controllers;

use App\Services\Events\EventOperationDocumentService;
use Illuminate\Http\Request;

class EventOperationPdfController extends Controller
{
    public function revision(Request $request, int $document, EventOperationDocumentService $service)
    {
        return $service->authenticated($request->user(), $document, $request->boolean('download'));
    }

    public function __invoke(Request $request, string $token, EventOperationDocumentService $service)
    {
        return $service->response($token, $request->boolean('download'));
    }
}
