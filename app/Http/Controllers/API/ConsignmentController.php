<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\Commercial\ConsignmentService;
use Illuminate\Http\Request;

final class ConsignmentController extends Controller
{
    public function __construct(private ConsignmentService $service) {}

    public function preview(Request $request, int $season): array
    {
        return ['data' => $this->service->preview($request->user(), $season, $request->all())];
    }

    public function scan(Request $request, int $season): array
    {
        return ['data' => $this->service->scan($request->user(), $season, $request->all())];
    }

    public function document(Request $request, int $season): array
    {
        $v = $request->validate(['file' => 'required|file', 'request_id' => 'required|uuid']);

        return ['data' => $this->service->document($request->user(), $season, $v['file'], $v['request_id'])];
    }

    public function intent(Request $request, string $uuid): array
    {
        return ['data' => $this->service->draftIntent($request->user(), $uuid, $request->all())];
    }

    public function report(Request $request)
    {
        $rows = $this->service->report($request->user(), $request->all());

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Cliente', 'Tipo', 'Temporada', 'Entregado', 'Devuelto', 'Abonado', 'Reembolsado', 'Saldo'], escape: '');
            $safe = fn ($value) => preg_match('/^\s*[=+@-]/u', $value) ? "'".$value : $value;
            foreach ($rows as $r) {
                fputcsv($out, [$safe($r['client_name']), $r['kind'], $safe($r['name']), ...array_map(fn ($key) => \App\Services\Commercial\Fixed::money($r[$key]), ['delivered_cents', 'returned_cents', 'paid_cents', 'refunded_cents', 'balance_cents'])], escape: '');
            }
            fclose($out);
        }, 'consignaciones.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    public function index(Request $request): array
    {
        return ['data' => $this->service->listing($request->user(), $request->all())];
    }

    public function store(Request $request): array
    {
        return ['data' => $this->service->create($request->user(), $request->all())];
    }

    public function show(Request $request, int $season): array
    {
        return ['data' => $this->service->show($request->user(), $season)];
    }

    public function receipt(Request $request, int $season, int $operation)
    {
        $account = $this->service->show($request->user(), $season);
        $movement = collect($account['movements'])->firstWhere('id', $operation);
        abort_unless($movement, 404);
        $lines = \Illuminate\Support\Facades\DB::table('commercial_lines')->where('operation_id', $operation)->get();

        return response()->view('panel.commercial.consignment-receipt', compact('account', 'movement', 'lines'))->header('Cache-Control', 'private, no-store');
    }

    public function command(Request $request, int $season, string $action): array
    {
        return ['data' => $this->service->command($request->user(), $season, $action, $request->all())];
    }
}
