<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\Events\EventOperationDocumentService;
use Illuminate\Http\Request;

class EventOperationDocumentController extends Controller
{
    private function rules(): array
    {
        return ['kind' => ['required', 'in:preparation,technician,consolidated,collection,intake'], 'resource_id' => ['required', 'integer', 'min:1']];
    }

    public function preview(Request $r, EventOperationDocumentService $s)
    {
        $data = $r->validate($this->rules());

        return response()->json(['data' => $s->preview($r->user(), $data['kind'], $data['resource_id'])])->header('Cache-Control', 'private, no-store');
    }

    public function generate(Request $r, EventOperationDocumentService $s)
    {
        $data = $r->validate($this->rules() + ['request_id' => ['required', 'uuid'], 'expected_version' => ['required', 'string', 'size:64']]);

        return response()->json(['data' => $s->generate($r->user(), $data), 'operation_id' => $data['request_id']])->header('Cache-Control', 'private, no-store');
    }
}
