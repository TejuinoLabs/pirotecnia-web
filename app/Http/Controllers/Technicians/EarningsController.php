<?php

namespace App\Http\Controllers\Technicians;

use App\Http\Controllers\Controller;
use App\Services\Commercial\Fixed;
use App\Services\Technicians\EarningsService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class EarningsController extends Controller
{
    public function __construct(private EarningsService $ledger) {}

    private function own(Request $r): bool
    {
        return $r->is('api/technician/*') || $r->attributes->get('earnings_own', false);
    }

    public function index(Request $r)
    {
        $web = ! $r->is('api/*');
        if ($web && $r->boolean('reset')) {
            $r->session()->forget('technician_filters.'.$r->user()->id);

            return redirect()->route('technicians.index');
        }
        if ($web && ! $r->query() && $r->session()->has('technician_filters.'.$r->user()->id)) {
            $r->merge($r->session()->get('technician_filters.'.$r->user()->id));
        }
        $filters = $this->validateInput($r, [
            'employee_id' => 'nullable|integer|min:1', 'event_id' => 'nullable|integer|min:1', 'q' => 'nullable|string|max:120',
            'status' => 'nullable|in:missing,unreviewed,estimated,pending,partial,paid,cancelled,outstanding,paid_history,partial_history,no_agreement,not_applicable',
            'view' => 'nullable|in:technicians,events,unreviewed,upcoming,history,payment,advance,configure,reconcile',
            'period' => 'nullable|in:week,month,last_month,year,all,custom', 'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d'.($r->filled('from') ? '|after_or_equal:from' : ''),
            'payment_from' => 'nullable|date_format:Y-m-d', 'payment_to' => 'nullable|date_format:Y-m-d'.($r->filled('payment_from') ? '|after_or_equal:payment_from' : ''),
            'method' => 'nullable|in:cash,transfer,other', 'sort' => 'nullable|in:event_date,event_id,event_name,employee_name,agreed_cents,paid_cents,outstanding_cents', 'direction' => 'nullable|in:asc,desc', 'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|in:15,25,30,60,100', 'section' => 'nullable|in:pending,paid,all',
        ]);
        $view = $filters['view'] ?? ($web ? 'technicians' : 'all');
        $period = $filters['period'] ?? 'all';
        $now = \Carbon\CarbonImmutable::now(config('mobile.event_timezone', 'America/Mexico_City'));
        $range = match ($period) {
            'week' => [$now->startOfWeek(), $now->endOfWeek()],'month' => [$now->startOfMonth(), $now->endOfMonth()],'last_month' => [$now->subMonthNoOverflow()->startOfMonth(), $now->subMonthNoOverflow()->endOfMonth()],'year' => [$now->startOfYear(), $now->endOfYear()],default => null
        };
        if ($range) {
            $filters['from'] = $range[0]->toDateString();
            $filters['to'] = $range[1]->toDateString();
        }
        if (! $this->own($r) && ($range || $period === 'custom')) {
            $filters['payment_from'] ??= $filters['from'] ?? null;
            $filters['payment_to'] ??= $filters['to'] ?? null;
        }
        if ($web) {
            $r->session()->put('technician_filters.'.$r->user()->id, collect($filters)->except(['view', 'page', 'event_id'])->all());
        }
        $filters['view'] = $view;
        $report = $this->ledger->report($r->user(), $filters, $this->own($r));
        if (! $web) {
            if ($r->filled('per_page')) {
                $total = count($report['assignments']);
                $perPage = (int) $filters['per_page'];
                $currentPage = (int) ($filters['page'] ?? 1);
                $report['assignments'] = array_slice($report['assignments'], ($currentPage - 1) * $perPage, $perPage);
                $report['pagination'] = ['current_page' => $currentPage, 'per_page' => $perPage, 'total' => $total, 'last_page' => max(1, (int) ceil($total / $perPage))];
            }

            return response()->json(['data' => $report])->header('Cache-Control', 'private, no-store');
        }
        if ($r->query('export') === 'pdf') {
            return Pdf::loadView('technicians.report', compact('report'))->setPaper('a4', 'landscape')->download('pagos-tecnicos.pdf')->header('Cache-Control', 'private, no-store');
        }
        if ($r->query('export') === 'csv') {
            return response()->streamDownload(function () use ($report) {
                $out = fopen('php://output', 'w');
                fwrite($out, "\xEF\xBB\xBF");
                fputcsv($out, ['Técnico', 'Evento', 'Fecha', 'Estado', 'Acordado MXN', 'Confirmado MXN', 'Pagado MXN', 'Saldo MXN'], ',', '"', '');
                foreach ($report['assignments'] as $a) {
                    fputcsv($out, [preg_match('/^[\s=+@\-]/', $a['employee_name']) ? "'".$a['employee_name'] : $a['employee_name'], $a['event_id'], $a['event_date'], self::statuses()[$a['status']], $a['agreed_cents'] === null ? 'Por determinar' : Fixed::money($a['agreed_cents']), Fixed::money($a['confirmed_cents']), $a['historical_amount_unknown'] ? 'Por determinar' : Fixed::money($a['paid_cents']), $a['outstanding_cents'] === null ? 'Por determinar' : Fixed::money($a['outstanding_cents'])], ',', '"', '');
                } fclose($out);
            }, 'pagos-tecnicos.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
        }
        $data = match ($view) {
            'technicians' => $report['technicians'],'history' => array_merge(array_map(fn ($p) => ['kind' => 'payment', 'data' => $p], $report['payments']), array_map(fn ($h) => ['kind' => 'historical', 'data' => $h], $report['historical_payments'])),default => $report['assignments']
        };
        $per = (int) ($filters['per_page'] ?? (in_array($view, ['payment', 'advance', 'configure', 'reconcile'], true) ? 100 : 15));
        $page = (int) ($filters['page'] ?? 1);
        $page = new \Illuminate\Pagination\LengthAwarePaginator(array_slice($data, ($page - 1) * $per, $per), count($data), $per, $page, ['path' => route('technicians.index'), 'query' => $r->except('page')]);
        $employees = DB::table('employees')->orderBy('name')->get(['id', 'name']);
        $selected = $r->filled('employee_id') ? DB::table('employees')->where('id', $r->integer('employee_id'))->first() : null;
        $rate = $selected ? DB::table('technician_default_rates')->where('employee_id', $selected->id)->first() : null;

        return view('technicians.index', ['report' => $report, 'employees' => $employees, 'statuses' => self::statuses(), 'key' => (string) Str::uuid(), 'filters' => $filters, 'view' => $view, 'page' => $page, 'selected' => $selected, 'rate' => $rate]);
    }

    public function eventEarnings(Request $request, int $event)
    {
        return response()->json(['data' => $this->ledger->eventEarnings($request->user(), $event)])->header('Cache-Control', 'private, no-store');
    }

    public function eventPaymentHistory(Request $request, int $event)
    {
        return response()->json(['data' => $this->ledger->eventPaymentHistory($request->user(), $event)])->header('Cache-Control', 'private, no-store');
    }

    public function bulk(Request $r)
    {
        $action = $r->input('action');
        $this->ledger->authorize($r->user(), $action === 'reconcile' ? 'reconcile' : 'configure');
        $rules = ['action' => 'required|in:configure,reconcile', 'employee_id' => 'required|integer|exists:employees,id', 'items' => 'required|array|min:1|max:100', 'items.*.event_id' => 'required|integer|distinct|exists:events,id', 'items.*.version' => 'required|integer|min:0', 'items.*.review_version' => 'required|integer|min:0', 'items.*.base' => 'nullable|string|max:15', 'items.*.paid' => 'nullable|string|max:15'];
        if ($action === 'configure') {
            $rules['items.*.base'] = 'required|string|max:15';
        } else {
            $rules += ['status' => 'required|in:paid_history,pending,partial_history,no_agreement,not_applicable', 'historical_paid_on' => 'nullable|date_format:Y-m-d|before_or_equal:today', 'notes' => 'nullable|string|max:4000', 'attachment' => 'nullable|file|mimes:pdf,jpg,jpeg,png|mimetypes:application/pdf,image/jpeg,image/png|max:5120'];
        }
        $data = $this->validateInput($r, $rules);
        if ($r->hasFile('attachment')) {
            $data['evidence_path'] = $r->file('attachment')->store('technician-reconciliations', 'local');
        }
        $service = app(\App\Services\Technicians\ReconciliationService::class);
        try {
            if ($action === 'configure') {
                $service->bulkCompensation($r->user(), (int) $data['employee_id'], array_values($data['items']));
            } else {
                $service->reconcile($r->user(), (int) $data['employee_id'], array_values($data['items']), $data);
            }
        } catch (\Throwable $e) {
            if (isset($data['evidence_path'])) {
                Storage::disk('local')->delete($data['evidence_path']);
            } throw $e;
        }

        return $r->is('api/*') ? response()->json(['message' => 'Cambios guardados.']) : back()->with('status', 'Se guardaron '.count($data['items']).' asignaciones.');
    }

    public function defaultRate(Request $r, int $employee)
    {
        $this->ledger->authorize($r->user(), 'configure');
        $data = $this->validateInput($r, ['base' => 'nullable|string|max:15', 'allowance' => 'sometimes|nullable|string|max:15', 'version' => 'required|integer|min:0']);
        app(\App\Services\Technicians\ReconciliationService::class)->rate($r->user(), $employee, $data);

        return $r->is('api/*') ? response()->json(['message' => 'Tarifa guardada.']) : back()->with('status', 'Tarifa guardada. Los acuerdos existentes no cambiaron.');
    }

    public function reconciliationEvidence(Request $r, int $review)
    {
        $record = DB::table('technician_reconciliations')->where('id', $review)->firstOrFail();
        if ($this->own($r)) {
            abort_unless(in_array($record->employee_id, $this->ledger->ownEmployeeIds($r->user())) && app(\App\Services\Inventory\InventoryAccess::class)->allowsEvent($r->user(), 'events.view_assigned', (int) $record->event_id), 403);
        } else {
            $this->ledger->authorize($r->user());
        }
        abort_unless($record->evidence_path && Storage::disk('local')->exists($record->evidence_path), 404, 'No hay evidencia adjunta.');

        return Storage::disk('local')->download($record->evidence_path, 'evidencia-historica-'.$record->id.'.'.pathinfo($record->evidence_path, PATHINFO_EXTENSION), ['Cache-Control' => 'private, no-store']);
    }

    public function reconciliationLink(Request $r, int $review)
    {
        $record = DB::table('technician_reconciliations')->where('id', $review)->firstOrFail();
        abort_unless(in_array($record->employee_id, $this->ledger->ownEmployeeIds($r->user())) && app(\App\Services\Inventory\InventoryAccess::class)->allowsEvent($r->user(), 'events.view_assigned', (int) $record->event_id), 403);
        $token = \Illuminate\Support\Facades\Crypt::encryptString(json_encode(['user' => $r->user()->id, 'review' => $review, 'expires' => now()->addMinutes(5)->timestamp], JSON_THROW_ON_ERROR));

        return response()->json(['data' => ['url' => route('technicians.document', ['kind' => 'review', 'token' => $token])]])->header('Cache-Control', 'private, no-store');
    }

    private function validateInput(Request $r, array $rules): array
    {
        return \Illuminate\Support\Facades\Validator::make($r->all(), $rules, [
            'uuid' => 'La operación de pago no es válida. Actualiza el formulario.',
            'date_format' => 'El campo :attribute debe usar el formato AAAA-MM-DD.',
            'before_or_equal' => 'La fecha de pago no puede ser posterior a hoy.',
            'after_or_equal' => 'La fecha final debe ser igual o posterior a la fecha inicial.',
            'mimes' => 'El comprobante debe ser un archivo PDF, JPG o PNG.',
            'mimetypes' => 'El contenido del comprobante debe ser PDF, JPG o PNG.',
            'file' => 'Selecciona un archivo válido para el comprobante.',
        ], ['items' => 'asignaciones', 'items.*.base' => 'remuneración acordada', 'items.*.paid' => 'importe histórico pagado', 'items.*.version' => 'revisión del acuerdo', 'items.*.review_version' => 'revisión histórica', 'items.*.event_id' => 'evento', 'historical_paid_on' => 'fecha real del pago histórico', 'employee_id' => 'técnico', 'event_id' => 'evento', 'base' => 'compensación base', 'bonus' => 'bonos', 'allowance' => 'viáticos', 'adjustment' => 'ajuste', 'cancellation' => 'acuerdo por cancelación', 'version' => 'revisión del acuerdo', 'allocations' => 'eventos e importes', 'allocations.*.amount' => 'importe del abono', 'allocations.*.event_id' => 'evento', 'paid_on' => 'fecha de pago', 'method' => 'método de pago', 'attachment' => 'comprobante', 'reference' => 'referencia', 'notes' => 'notas administrativas', 'reason' => 'motivo', 'from' => 'inicio de eventos', 'to' => 'fin de eventos', 'payment_from' => 'inicio de pagos', 'payment_to' => 'fin de pagos', 'status' => 'estado'])->validate();
    }

    public static function statuses(): array
    {
        return ['unreviewed' => 'Sin revisar', 'paid_history' => 'Pagado históricamente', 'partial_history' => 'Pago parcial histórico', 'no_agreement' => 'Sin remuneración acordada', 'not_applicable' => 'Sin remuneración aplicable', 'outstanding' => 'Con saldo por pagar', 'missing' => 'Sin compensación', 'estimated' => 'Estimada', 'pending' => 'Pendiente', 'partial' => 'Pago parcial', 'paid' => 'Pagado', 'cancelled' => 'Cancelado'];
    }

    public function configure(Request $r, int $employee, int $event)
    {
        $this->ledger->authorize($r->user(), 'configure');
        $data = $this->validateInput($r, ['version' => 'required|integer|min:0', 'base' => 'required|string|max:15', 'bonus' => 'nullable|string|max:15', 'allowance' => 'nullable|string|max:15', 'adjustment' => 'nullable|string|max:15', 'cancellation' => 'nullable|string|max:15', 'notes' => 'nullable|string|max:4000']);
        $result = $this->ledger->configure($r->user(), $employee, $event, $data);

        return $r->is('api/*') ? response()->json(['data' => $result]) : back()->with('status', 'Compensación guardada.');
    }

    public function pay(Request $r)
    {
        $this->ledger->authorize($r->user(), 'pay');
        $data = $this->validateInput($r, ['kind' => 'nullable|in:settlement,advance', 'employee_id' => 'required|integer|exists:employees,id', 'idempotency_key' => 'required|uuid', 'method' => 'required|in:cash,transfer,other', 'paid_on' => 'required|date_format:Y-m-d|before_or_equal:today', 'reference' => 'nullable|string|max:255', 'notes' => 'nullable|string|max:4000', 'attachment' => 'nullable|file|mimes:pdf,jpg,jpeg,png|mimetypes:application/pdf,image/jpeg,image/png|max:5120', 'allocations' => 'required|array|min:1|max:100', 'allocations.*.event_id' => 'required|integer|distinct|exists:events,id', 'allocations.*.amount' => 'required|string|max:15']);
        unset($data['attachment']);
        if ($r->hasFile('attachment')) {
            $data['attachment_path'] = $r->file('attachment')->store('technician-receipts', 'local');
        }
        try {
            $id = $this->ledger->pay($r->user(), $data);
        } catch (\Throwable $e) {
            if (isset($data['attachment_path'])) {
                Storage::disk('local')->delete($data['attachment_path']);
            } throw $e;
        }
        if (isset($data['attachment_path']) && DB::table('technician_payments')->where('id', $id)->value('attachment_path') !== $data['attachment_path']) {
            Storage::disk('local')->delete($data['attachment_path']);
        }

        return $r->is('api/*') ? response()->json(['data' => ['id' => $id]], 201) : back()->with('status', 'Pago registrado. Folio '.$id.'.');
    }

    public function reverse(Request $r, int $payment)
    {
        $this->ledger->authorize($r->user(), 'reverse');
        $data = $this->validateInput($r, ['reason' => 'required|string|min:5|max:2000']);
        $this->ledger->reverse($r->user(), $payment, $data['reason']);

        return $r->is('api/*') ? response()->json(['message' => 'Pago revertido.']) : back()->with('status', 'Pago revertido; el historial se conserva.');
    }

    public function receipt(Request $r, int $payment)
    {
        $receipt = $this->ledger->payment($r->user(), $payment, $this->own($r));

        return Pdf::loadView('technicians.receipt', $receipt)->download('pago-tecnico-'.$payment.'.pdf')->header('Cache-Control', 'private, no-store');
    }

    public function receiptLink(Request $r, int $payment)
    {
        $this->ledger->payment($r->user(), $payment, true);
        $token = \Illuminate\Support\Facades\Crypt::encryptString(json_encode(['user' => $r->user()->id, 'payment' => $payment, 'expires' => now()->addMinutes(5)->timestamp], JSON_THROW_ON_ERROR));

        return response()->json(['data' => ['url' => route('technicians.document', ['token' => $token, 'kind' => $r->query('kind') === 'attachment' ? 'attachment' : 'receipt'])]])->header('Cache-Control', 'private, no-store');
    }

    public function document(Request $r, string $kind, string $token)
    {
        try {
            $data = json_decode(\Illuminate\Support\Facades\Crypt::decryptString($token), true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            abort(404);
        }
        abort_unless(($data['expires'] ?? 0) >= now()->timestamp, 410, 'El enlace venció. Abre de nuevo el comprobante desde Mis ganancias.');
        $actor = \App\Models\User::findOrFail($data['user']);
        if ($kind !== 'review') {
            $this->ledger->payment($actor, (int) $data['payment'], true);
        }
        $r->setUserResolver(fn () => $actor);
        // These download actions normally use route context; force the own scope here.
        $r->attributes->set('earnings_own', true);

        if ($kind === 'review') {
            return $this->reconciliationEvidence($r, (int) $data['review']);
        }

        return $kind === 'attachment' ? $this->attachment($r, (int) $data['payment']) : $this->receipt($r, (int) $data['payment']);
    }

    public function attachment(Request $r, int $payment)
    {
        $receipt = $this->ledger->payment($r->user(), $payment, $this->own($r));
        $path = $receipt['payment']->attachment_path;
        abort_unless($path && Storage::disk('local')->exists($path), 404, 'No hay comprobante adjunto.');

        return Storage::disk('local')->download($path, 'comprobante-'.$payment.'.'.pathinfo($path, PATHINFO_EXTENSION), ['Cache-Control' => 'private, no-store']);
    }
}
