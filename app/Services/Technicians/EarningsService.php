<?php

namespace App\Services\Technicians;

use App\Models\User;
use App\Services\Commercial\Fixed;
use App\Services\Inventory\AuditService;
use App\Services\Inventory\InventoryAccess;
use App\Services\Inventory\InventoryTransaction;
use App\Services\Mobile\MobileNotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** MXN cents throughout. Payments and allocations are append-only; reversal is a separate record. */
class EarningsService
{
    public function authorize(User $actor, string $action = 'view'): void
    {
        app(InventoryAccess::class)->authorize($actor, 'technicians.'.$action);
        if (app(\App\Services\Authorization\AuthorizationService::class)->scoped($actor)) {
            $financial = match ($action) {
                'configure' => 'finance.amounts.edit', 'reconcile' => 'finance.reconcile', 'pay' => 'finance.payment.record', default => null
            };
            if ($financial) {
                app(\App\Services\Authorization\AuthorizationService::class)->authorize($actor, $financial);
            }
        }
    }

    public function ownEmployeeIds(User $actor): array
    {
        abort_unless($actor->status === 'active', 403, 'La cuenta está desactivada.');
        abort_unless(app(\App\Services\Authorization\EventAccess::class)->any($actor, 'events.view_assigned'), 403);

        return DB::table('employees')->where('user_id', $actor->id)->where('status', 'active')->pluck('id')->all();
    }

    public function report(User $actor, array $filters = [], bool $own = false): array
    {
        if (! $own) {
            $this->authorize($actor);
        }
        $ids = $own ? $this->ownEmployeeIds($actor) : null;
        $pairs = DB::table('employee_event')->select('employee_id', 'event_id')->union(DB::table('technician_compensations')->select('employee_id', 'event_id'))->union(DB::table('technician_reconciliations')->select('employee_id', 'event_id'));
        $query = DB::query()->fromSub($pairs, 'pairs')->join('employees', 'employees.id', '=', 'pairs.employee_id')->join('events', 'events.id', '=', 'pairs.event_id')
            ->leftJoin('employee_event as assignment', fn ($j) => $j->on('assignment.employee_id', '=', 'pairs.employee_id')->on('assignment.event_id', '=', 'pairs.event_id'))
            ->leftJoin('technician_compensations as c', fn ($j) => $j->on('c.employee_id', '=', 'pairs.employee_id')->on('c.event_id', '=', 'pairs.event_id'))
            ->leftJoin('technician_reconciliations as h', fn ($j) => $j->on('h.employee_id', '=', 'pairs.employee_id')->on('h.event_id', '=', 'pairs.event_id'))
            ->leftJoin('technician_default_rates as rate', 'rate.employee_id', '=', 'pairs.employee_id')
            ->select('pairs.*', 'employees.name as employee_name', 'employees.photo', 'employees.image_url as profile_image', 'events.client_name as event_name', 'events.event_date', 'events.status as event_status', 'assignment.salary', 'assignment.allowance_cents as proposed_allowance_cents', 'c.id as compensation_id', 'c.base_cents', 'c.bonus_cents', 'c.allowance_cents', 'c.adjustment_cents', 'c.cancellation_cents', 'c.version', 'c.notes', 'h.id as reconciliation_id', 'h.status as reconciliation_status', 'h.historical_paid_cents', 'h.historical_paid_on', 'h.reviewed_at', 'h.version as review_version', 'h.evidence_path', 'rate.base_cents as default_rate_cents', 'rate.version as rate_version')
            ->selectRaw('(SELECT COUNT(*) FROM technician_payment_allocations a WHERE a.compensation_id=c.id) as transaction_count')
            ->selectRaw('(SELECT COUNT(*) FROM mobile_event_protocols p WHERE p.event_id=events.id AND p.status=?) as completed_protocols', ['closed']);
        if ($ids !== null) {
            $query->whereIn('pairs.employee_id', $ids);
        }
        if ($own) {
            app(\App\Services\Authorization\EventAccess::class)->filter($actor, $query, 'events.view_assigned');
        }
        // Restrict at the source; personal event reads never hydrate the whole ledger.
        foreach (['employee_id', 'event_id'] as $field) {
            if (! empty($filters[$field]) && ($own || $field === 'event_id')) {
                $query->where('pairs.'.$field, (int) $filters[$field]);
            }
        }
        if (! empty($filters['from'])) {
            $query->whereDate('events.event_date', '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $query->whereDate('events.event_date', '<=', $filters['to']);
        }
        $all = $query->orderBy('events.event_date')->get();
        $photos = ! $own && auth()->id() === $actor->id ? app(\App\Services\Admin\AdminMediaService::class)->presentMany($all->pluck('profile_image')) : [];
        $all->each(function ($record) use ($photos) {
            $record->photo = $photos[$record->profile_image] ?? $record->profile_image ?? $record->photo;
        });
        $paid = DB::table('technician_payment_allocations')->whereIn('compensation_id', $all->pluck('compensation_id')->filter())->whereNotIn('payment_id', DB::table('technician_payment_reversals')->select('payment_id'))->groupBy('compensation_id')->selectRaw('compensation_id, SUM(amount_cents) as total')->pluck('total', 'compensation_id');
        $allRows = $all->map(fn ($r) => $this->project($r, (int) ($paid[$r->compensation_id] ?? 0), $own));
        $scope = $allRows->filter(function ($a) use ($filters) {
            if (! empty($filters['employee_id']) && $a['employee_id'] != (int) $filters['employee_id']) {
                return false;
            }
            if (! empty($filters['event_id']) && $a['event_id'] != (int) $filters['event_id']) {
                return false;
            }
            if (! empty($filters['q']) && ! str_contains(mb_strtolower($a['event_name']), mb_strtolower($filters['q'])) && (string) $a['event_id'] !== ltrim($filters['q'], '#')) {
                return false;
            }

            return true;
        });
        $dated = $scope->filter(fn ($a) => (empty($filters['from']) || substr($a['event_date'], 0, 10) >= $filters['from']) && (empty($filters['to']) || substr($a['event_date'], 0, 10) <= $filters['to']));
        $summary = ['confirmed' => 0, 'paid' => 0, 'outstanding' => 0, 'estimated' => 0, 'missing' => 0, 'confirmed_paid' => 0, 'advance_paid' => 0, 'review_credit' => 0, 'historical_paid' => 0, 'settled_unknown' => 0, 'unknown_balances' => 0, 'historical_unreviewed' => 0, 'historical_reviewed' => 0, 'period_paid' => 0, 'unknown_received' => 0];
        $technicians = [];
        foreach ($dated as $a) {
            $summary['confirmed'] += $a['confirmed_cents'];
            $summary['paid'] += $a['paid_cents'];
            $summary['outstanding'] += $a['outstanding_cents'] ?? 0;
            $summary['estimated'] += $a['estimated_cents'];
            $summary['missing'] += $a['compensation_id'] === null && $a['reconciliation_status'] !== 'not_applicable' ? 1 : 0;
            $summary['unknown_balances'] += $a['outstanding_cents'] === null ? 1 : 0;
            $summary['historical_unreviewed'] += $a['needs_review'] ? 1 : 0;
            $summary['historical_reviewed'] += $a['historical'] && ! $a['needs_review'] && ($a['reconciliation_id'] !== null || $a['compensation_id'] !== null) ? 1 : 0;
            $summary['historical_paid'] += $a['historical_paid_cents'] ?? 0;
            $summary['unknown_received'] += $a['historical_amount_unknown'] ? 1 : 0;
            $summary['confirmed_paid'] += min($a['paid_cents'], $a['confirmed_cents']);
            $summary['advance_paid'] += $a['lifecycle'] === 'upcoming' ? $a['paid_cents'] : 0;
            $summary['review_credit'] += $a['lifecycle'] !== 'upcoming' ? max(0, $a['paid_cents'] - $a['confirmed_cents']) : 0;
            $summary['settled_unknown'] += $a['historical_amount_unknown'] ? max(0, $a['confirmed_cents'] - $a['paid_cents']) : 0;
            $id = $a['employee_id'];
            $technicians[$id] ??= ['employee_id' => $id, 'name' => $a['employee_name'], 'photo_url' => $a['photo_url'], 'confirmed_cents' => 0, 'paid_cents' => 0, 'outstanding_cents' => 0, 'estimated_cents' => 0, 'unpaid' => 0, 'partial' => 0, 'paid' => 0, 'unreviewed' => 0, 'unknown' => 0, 'unknown_received' => 0, 'default_rate_cents' => $a['default_rate_cents'], 'rate_version' => $a['rate_version']];
            foreach (['confirmed_cents', 'paid_cents', 'outstanding_cents', 'estimated_cents'] as $key) {
                $technicians[$id][$key] += $a[$key] ?? 0;
            }
            if ($a['completed'] && in_array($a['status'], ['pending', 'partial', 'paid', 'paid_history'], true)) {
                $key = match ($a['status']) {
                    'pending' => 'unpaid','partial' => 'partial',default => 'paid'
                };
                $technicians[$id][$key]++;
            }
            $technicians[$id]['unknown_received'] += $a['historical_amount_unknown'] ? 1 : 0;
            $technicians[$id]['unreviewed'] += $a['needs_review'] ? 1 : 0;
            $technicians[$id]['unknown'] += $a['outstanding_cents'] === null ? 1 : 0;
        }
        usort($technicians, fn ($a, $b) => ($b['outstanding_cents'] <=> $a['outstanding_cents']) ?: ($b['unreviewed'] <=> $a['unreviewed']) ?: strcasecmp($a['name'], $b['name']));
        $eventStates = [];
        foreach ($allRows->whereIn('event_id', $dated->pluck('event_id')->unique())->groupBy('event_id') as $id => $group) {
            $eventStates[$id] = $group->contains(fn ($a) => $a['lifecycle'] === 'cancelled') ? 'cancelled'
                : ($group->contains(fn ($a) => $a['lifecycle'] === 'upcoming') ? 'upcoming'
                : ($group->contains(fn ($a) => ($a['outstanding_cents'] ?? 0) > 0) ? ($group->contains(fn ($a) => $a['paid_cents'] > 0) ? 'partial' : 'unpaid')
                : ($group->contains(fn ($a) => $a['needs_review'] || $a['outstanding_cents'] === null) ? 'unreviewed'
                : ($group->every(fn ($a) => $a['status'] === 'not_applicable') ? 'not_applicable'
                : ($group->every(fn ($a) => in_array($a['status'], ['paid', 'paid_history', 'not_applicable'], true)) ? 'paid' : 'unpaid')))));
        }
        $summary['assigned_events_count'] = count($eventStates);
        $summary['pending_events_count'] = $dated->filter(fn ($row) => ($row['outstanding_cents'] ?? 0) > 0)->pluck('event_id')->unique()->count();
        $summary['paid_events_count'] = $dated->whereIn('status', ['paid', 'paid_history'])->pluck('event_id')->unique()->count();
        $view = $filters['view'] ?? 'all';
        $rows = $dated->filter(function ($a) use ($filters, $view) {
            if (! empty($filters['status'])) {
                if ($filters['status'] === 'outstanding' ? ! ($a['outstanding_cents'] > 0) : ($a['status'] !== $filters['status'] && $a['reconciliation_status'] !== $filters['status'])) {
                    return false;
                }
            }

            return match ($view) {
                'events' => $a['lifecycle'] === 'completed' || (! empty($filters['status']) && $filters['status'] === 'cancelled' && $a['lifecycle'] === 'cancelled'),
                'unreviewed' => $a['needs_review'] || (! empty($filters['status']) && $a['reconciliation_id'] !== null),
                'upcoming','advance' => $a['lifecycle'] === 'upcoming',
                'payment' => ($a['outstanding_cents'] ?? 0) > 0 && $a['compensation_id'] !== null,
                'reconcile' => $a['historical'], default => true,
            };
        })->values();
        if (isset($filters['section'])) {
            $rows = $rows->filter(fn ($row) => match ($filters['section']) {
                'pending' => ($row['outstanding_cents'] ?? 0) > 0,
                'paid' => in_array($row['status'], ['paid', 'paid_history'], true),
                default => true,
            })->values();
        }
        $sort = $filters['sort'] ?? 'event_date';
        $direction = ($filters['direction'] ?? 'asc') === 'desc' ? -1 : 1;
        if (! empty($filters['status'])) {
            $visibleTechnicians = $rows->pluck('employee_id')->unique()->all();
            $technicians = array_values(array_filter($technicians, fn ($t) => in_array($t['employee_id'], $visibleTechnicians, true)));
        }
        $rows = $rows->sort(fn ($a, $b) => $direction * ($a[$sort] <=> $b[$sort]))->values()->all();
        // Cash period is based on payment dates, never event dates or reconciliation timestamps.
        $p = DB::table('technician_payments as p')->join('employees as e', 'e.id', '=', 'p.employee_id')->leftJoin('users as u', 'u.id', '=', 'p.created_by')->leftJoin('technician_payment_reversals as r', 'r.payment_id', '=', 'p.id');
        if ($ids !== null) {
            $p->whereIn('p.employee_id', $ids);
            $p->whereNotExists(fn ($q) => $q->selectRaw('1')->from('technician_payment_allocations as pa')->join('technician_compensations as pc', 'pc.id', '=', 'pa.compensation_id')->whereColumn('pa.payment_id', 'p.id')->whereNotIn('pc.event_id', app(\App\Services\Authorization\EventAccess::class)->ids($actor, 'events.view_assigned')));
        }
        if (! empty($filters['employee_id'])) {
            $p->where('p.employee_id', $filters['employee_id']);
        }
        if (! empty($filters['event_id']) || ! empty($filters['q'])) {
            $p->whereIn('p.id', DB::table('technician_payment_allocations as a')->join('technician_compensations as c', 'c.id', '=', 'a.compensation_id')->whereIn('c.event_id', $scope->pluck('event_id')->unique())->select('a.payment_id'));
        }
        foreach (['payment_from' => '>=', 'payment_to' => '<='] as $key => $op) {
            if (! empty($filters[$key])) {
                $p->whereDate('p.paid_on', $op, $filters[$key]);
            }
        }
        if (! empty($filters['method'])) {
            $p->where('p.method', $filters['method']);
        }
        $payments = $p->orderByDesc('p.paid_on')->orderByDesc('p.id')->get(['p.id', 'p.employee_id', 'e.name as employee_name', 'p.amount_cents', 'p.method', 'p.paid_on', 'p.reference', 'p.created_by', 'p.notes', 'p.attachment_path', 'u.name as recorded_by', 'r.id as reversal_id'])->map(function ($p) use ($own, &$summary) {
            if (! $p->reversal_id) {
                $summary['period_paid'] += (int) $p->amount_cents;
            }
            $p->receipt_url = url('/api/technician/earnings/payments/'.$p->id.'/receipt');
            $p->attachment_url = $p->attachment_path ? url('/api/technician/earnings/payments/'.$p->id.'/attachment') : null;
            unset($p->attachment_path);
            if ($own) {
                unset($p->created_by,$p->notes,$p->recorded_by);
            }

            return $p;
        })->all();
        $historical = $scope->filter(fn ($a) => $a['reconciliation_id'] !== null)->map(function ($a) {
            return ['id' => $a['reconciliation_id'], 'employee_id' => $a['employee_id'], 'employee_name' => $a['employee_name'], 'event_id' => $a['event_id'], 'event_name' => $a['event_name'], 'status' => $a['reconciliation_status'], 'amount_cents' => $a['historical_paid_cents'], 'paid_on' => $a['historical_paid_on'], 'reviewed_at' => $a['reviewed_at'], 'evidence_url' => $a['has_evidence'] ? url('/api/technician/earnings/reconciliations/'.$a['reconciliation_id'].'/link') : null];
        })->values()->all();

        return ['currency' => 'MXN', 'summary' => $summary, 'events' => array_count_values($eventStates), 'technicians' => $own ? [] : array_values($technicians), 'assignments' => $rows, 'payments' => $payments, 'historical_payments' => $historical, 'filter_scope' => ['event_from' => $filters['from'] ?? null, 'event_to' => $filters['to'] ?? null, 'payment_from' => $filters['payment_from'] ?? null, 'payment_to' => $filters['payment_to'] ?? null]];
    }

    public function eventEarnings(User $actor, int $event): array
    {
        $row = $this->personalEventReport($actor, $event)['assignments'][0];
        $base = $row['base_cents'];
        // No agreement means allowance is unknown, never an implied zero.
        $allowance = $row['compensation_id'] === null ? $row['proposed_allowance_cents'] : $row['allowance_cents'];

        return ['event_id' => $event, 'event_name' => $row['event_name'], 'event_date' => $row['event_date'], 'currency' => 'MXN',
            'base_cents' => $base, 'allowance_cents' => $allowance,
            'base_and_allowance_cents' => $base === null || $allowance === null ? null : $base + $allowance,
            'is_estimated' => $row['compensation_id'] === null || $row['lifecycle'] === 'upcoming',
            'has_other_concepts' => $row['bonus_cents'] !== 0 || $row['adjustment_cents'] !== 0 || $row['lifecycle'] === 'cancelled'];
    }

    private function personalEventReport(User $actor, int $event): array
    {
        $ids = $this->ownEmployeeIds($actor);
        abort_unless(app(InventoryAccess::class)->allowsEvent($actor, 'events.view_assigned', $event), 403);
        $report = $this->report($actor, ['event_id' => $event], true);
        $rows = $report['assignments'];
        // Multiple employee records must never silently choose another agreement.
        abort_unless(count($rows) === 1 && in_array($rows[0]['employee_id'], $ids), 404);

        return $report;
    }

    public function eventPaymentHistory(User $actor, int $event): array
    {
        $report = $this->personalEventReport($actor, $event);
        $row = $report['assignments'][0];
        $payments = DB::table('technician_payment_allocations as a')
            ->join('technician_compensations as c', 'c.id', '=', 'a.compensation_id')
            ->join('technician_payments as p', 'p.id', '=', 'a.payment_id')
            ->leftJoin('technician_payment_reversals as r', 'r.payment_id', '=', 'p.id')
            ->where('c.event_id', $event)->where('c.employee_id', $row['employee_id'])
            ->where('p.employee_id', $row['employee_id'])
            ->orderByDesc('p.paid_on')->orderByDesc('p.id')
            ->get(['p.id', 'a.amount_cents', 'p.paid_on', 'p.method', 'p.reference', 'r.id as reversal_id', 'p.attachment_path'])
            ->map(function ($payment) {
                $payment->amount_cents = (int) $payment->amount_cents;
                $payment->receipt_url = url('/api/technician/earnings/payments/'.$payment->id.'/receipt');
                $payment->attachment_url = $payment->attachment_path ? url('/api/technician/earnings/payments/'.$payment->id.'/attachment') : null;
                unset($payment->attachment_path);

                return $payment;
            })->all();
        $historical = $report['historical_payments'];

        return ['assignment' => $row, 'payments' => $payments, 'historical_payments' => $historical];
    }

    private function project(object $r, int $ledgerPaid, bool $own = false): array
    {
        $proposal = $r->salary === null ? null : $this->money((string) $r->salary, 'salary');
        $base = $r->compensation_id ? (int) $r->base_cents : $proposal;
        $review = $r->reconciliation_status;
        $past = \Carbon\CarbonImmutable::parse($r->event_date, config('mobile.event_timezone', 'America/Mexico_City'))->isPast();
        $cancelled = $r->event_status === 'cancelled';
        $complete = ! $cancelled && ($r->event_status === 'closed' || $r->completed_protocols > 0 || in_array($review, ['pending', 'partial_history', 'paid_history', 'not_applicable'], true));
        $needsReview = $past && $review === null && ! $cancelled && (! $r->compensation_id || ! $complete);
        $unknown = $review === 'no_agreement' || $needsReview || ($complete && ! $r->compensation_id && $review !== 'not_applicable' && $review !== 'paid_history');
        $agreed = $base === null ? null : $base + (int) $r->bonus_cents + (int) $r->allowance_cents + (int) $r->adjustment_cents;
        $total = $cancelled ? (int) ($r->cancellation_cents ?? 0) : ($r->compensation_id ? $agreed : null);
        if ($review === 'not_applicable') {
            $total = 0;
        }
        $confirmed = (! $unknown && ($complete || $cancelled)) ? ($total ?? 0) : 0;
        $historicalPaid = $r->historical_paid_cents === null ? null : (int) $r->historical_paid_cents;
        $paid = $ledgerPaid + ($historicalPaid ?? 0);
        $unknownHistoricalAmount = $review === 'paid_history' && $historicalPaid === null;
        $outstanding = $unknown ? null : ($review === 'paid_history' ? 0 : max(0, $confirmed - $paid));
        $status = $review === 'paid_history' ? 'paid_history' : ($review === 'not_applicable' ? 'not_applicable' : ($unknown ? ($base === null ? 'missing' : 'unreviewed') : ($base === null ? 'missing' : ($cancelled && $r->cancellation_cents === null ? 'cancelled' : ($total === $paid ? 'paid' : ($paid > 0 ? 'partial' : ($complete || $cancelled ? 'pending' : 'estimated')))))));
        $lifecycle = $cancelled ? 'cancelled' : ($needsReview || $review === 'no_agreement' ? 'review' : ($complete ? 'completed' : ($past ? 'review' : 'upcoming')));
        $photo = $r->photo;
        $photoUrl = $photo && ! preg_match('~^(?:javascript:|data:)~i', $photo) ? (filter_var($photo, FILTER_VALIDATE_URL) ? $photo : asset('storage/'.ltrim($photo, '/'))) : null;
        $row = ['employee_id' => $r->employee_id, 'employee_name' => $r->employee_name, 'photo_url' => $photoUrl, 'event_id' => $r->event_id, 'event_name' => $r->event_name, 'event_date' => $r->event_date, 'has_transactions' => $r->transaction_count > 0, 'compensation_id' => $r->compensation_id, 'version' => (int) ($r->version ?? 0), 'base_cents' => $base, 'bonus_cents' => (int) $r->bonus_cents, 'allowance_cents' => (int) $r->allowance_cents, 'adjustment_cents' => (int) $r->adjustment_cents, 'cancellation_cents' => $r->cancellation_cents === null ? null : (int) $r->cancellation_cents, 'proposed_cents' => $proposal, 'proposed_allowance_cents' => $r->proposed_allowance_cents === null ? null : (int) $r->proposed_allowance_cents, 'agreed_cents' => $review === 'not_applicable' ? 0 : ($review === 'no_agreement' ? null : ($r->compensation_id ? $agreed : null)), 'payable_cents' => $unknown ? null : $total, 'confirmed_cents' => $confirmed, 'paid_cents' => $paid, 'ledger_paid_cents' => $ledgerPaid, 'outstanding_cents' => $outstanding, 'available_cents' => $unknown || $review === 'paid_history' ? 0 : max(0, ($total ?? 0) - $paid), 'estimated_cents' => $lifecycle === 'upcoming' ? ($total ?? $proposal ?? 0) : 0, 'completed' => $complete, 'historical' => $past, 'lifecycle' => $lifecycle, 'status' => $status, 'review_required' => $total !== null && $paid > $total, 'needs_review' => $needsReview, 'reconciliation_id' => $r->reconciliation_id, 'reconciliation_status' => $review ?? ($needsReview ? 'unreviewed' : null), 'historical_paid_cents' => $historicalPaid, 'historical_paid_on' => $r->historical_paid_on, 'historical_amount_unknown' => $unknownHistoricalAmount, 'reviewed_at' => $r->reviewed_at, 'review_version' => (int) ($r->review_version ?? 0), 'has_evidence' => $r->evidence_path !== null, 'default_rate_cents' => $r->default_rate_cents === null ? null : (int) $r->default_rate_cents, 'rate_version' => (int) ($r->rate_version ?? 0)];
        if (! $own) {
            $row['notes'] = $r->notes;
        }

        return $row;
    }

    public function configure(User $actor, int $employee, int $event, array $data, bool $reconciling = false): array
    {
        $this->authorize($actor, $reconciling ? 'reconcile' : 'configure');

        return app(InventoryTransaction::class)->run(function () use ($actor, $employee, $event, $data, $reconciling) {
            DB::table('employees')->where('id', $employee)->lockForUpdate()->firstOrFail();
            DB::table('events')->where('id', $event)->lockForUpdate()->firstOrFail();
            $old = DB::table('technician_compensations')->where('employee_id', $employee)->where('event_id', $event)->first();
            abort_unless($old || DB::table('employee_event')->where('employee_id', $employee)->where('event_id', $event)->exists(), 422, 'El técnico no está asignado a este evento.');
            $this->valid((int) ($data['version'] ?? 0) === (int) ($old->version ?? 0), 'version', 'El acuerdo cambió. Actualiza antes de guardar.');
            $review = DB::table('technician_reconciliations')->where('employee_id', $employee)->where('event_id', $event)->first();
            $this->valid($reconciling || ! $review || $review->status !== 'paid_history', 'base', 'Corrige los acuerdos liquidados históricamente desde Conciliar para conservar sus importes conocidos o desconocidos.');
            $values = [];
            foreach (['base', 'bonus', 'allowance', 'adjustment'] as $field) {
                $values[$field.'_cents'] = $this->money($data[$field] ?? ($field === 'base' ? null : '0'), $field, $field === 'adjustment');
            }
            if ($values['allowance_cents'] !== (int) ($old->allowance_cents ?? 0) && app(\App\Services\Authorization\AuthorizationService::class)->scoped($actor)) {
                app(\App\Services\Authorization\AuthorizationService::class)->authorize($actor, 'finance.allowance.record');
            }
            $values['cancellation_cents'] = isset($data['cancellation']) && $data['cancellation'] !== '' ? $this->money($data['cancellation'], 'cancellation') : null;
            $total = array_sum(array_intersect_key($values, array_flip(['base_cents', 'bonus_cents', 'allowance_cents', 'adjustment_cents'])));
            $this->valid($total >= 0, 'adjustment', 'El total acordado no puede ser negativo.');
            if ($old) {
                $paid = DB::table('technician_payment_allocations as a')->where('compensation_id', $old->id)->whereNotIn('payment_id', DB::table('technician_payment_reversals')->select('payment_id'))->sum('amount_cents');
                $paid += $reconciling ? 0 : (int) ($review->historical_paid_cents ?? 0);
                $cancelled = DB::table('events')->where('id', $event)->value('status') === 'cancelled';
                $this->valid(($cancelled ? ($values['cancellation_cents'] ?? 0) : $total) >= (int) $paid, 'base', 'El acuerdo no puede ser menor que lo pagado. Registra primero la reversión correspondiente.');
            }
            $values += ['notes' => $data['notes'] ?? null, 'version' => (int) ($old->version ?? 0) + 1, 'updated_by' => $actor->id, 'updated_at' => now()];
            if ($old) {
                DB::table('technician_compensations')->where('id', $old->id)->update($values);
                $id = $old->id;
            } else {
                $id = DB::table('technician_compensations')->insertGetId($values + ['event_id' => $event, 'employee_id' => $employee, 'created_at' => now()]);
            }
            app(AuditService::class)->record($actor->id, 'technician_compensation_changed', 'technician_compensation', $id, $values, (array) $old);
            if (! $reconciling && $review && in_array($review->status, ['no_agreement', 'not_applicable'], true)) {
                DB::table('technician_reconciliations')->where('id', $review->id)->update(['status' => 'pending', 'version' => $review->version + 1, 'updated_at' => now()]);
                app(AuditService::class)->record($actor->id, 'technician_reconciliation_reopened', 'technician_reconciliation', $review->id, ['status' => 'pending'], (array) $review);
            }
            $this->notify($employee, 'Compensación actualizada', 'Se actualizó tu acuerdo para un evento. Consulta Mis ganancias.', $event);

            return ['id' => $id, 'version' => $values['version']];
        });
    }

    public function pay(User $actor, array $data): int
    {
        \Illuminate\Support\Facades\Gate::forUser($actor)->authorize('create', \App\Models\TechnicianPayment::class);
        if (app(\App\Services\Authorization\AuthorizationService::class)->scoped($actor)) {
            app(\App\Services\Authorization\AuthorizationService::class)->authorize($actor, 'finance.payment.record');
            app(\App\Services\Authorization\AuthorizationService::class)->authorize($actor, 'finance.payment.approve');
        }

        return app(InventoryTransaction::class)->run(function () use ($actor, $data) {
            $employee = (int) $data['employee_id'];
            DB::table('employees')->where('id', $employee)->lockForUpdate()->firstOrFail();
            abort_if(DB::table('employees')->where('id', $employee)->where('user_id', $actor->id)->exists(), 403, 'El pago propio requiere otra persona autorizada.');
            $allocations = $data['allocations'];
            usort($allocations, fn ($a, $b) => $a['event_id'] <=> $b['event_id']);
            $hash = hash('sha256', json_encode([$employee, $data['method'], $data['paid_on'], $data['reference'] ?? null, $data['notes'] ?? null, $allocations], JSON_THROW_ON_ERROR));
            $existing = DB::table('technician_payments')->where('idempotency_key', $data['idempotency_key'])->first();
            if ($existing) {
                $this->valid($existing->payload_hash === $hash, 'idempotency_key', 'Esta operación ya se utilizó con datos diferentes.');

                return $existing->id;
            }
            $sum = 0;
            $items = [];
            foreach ($allocations as $a) {
                $event = DB::table('events')->where('id', $a['event_id'])->lockForUpdate()->firstOrFail();
                $c = DB::table('technician_compensations')->where('event_id', $event->id)->where('employee_id', $employee)->lockForUpdate()->first();
                $this->valid($c !== null, 'allocations', 'Configura y guarda la compensación antes de registrar el pago.');
                $this->valid(! isset($items[$c->id]), 'allocations', 'Selecciona cada evento una sola vez.');
                $amount = $this->money($a['amount'], 'allocations');
                $paid = (int) DB::table('technician_payment_allocations')->where('compensation_id', $c->id)->whereNotIn('payment_id', DB::table('technician_payment_reversals')->select('payment_id'))->sum('amount_cents');
                $review = DB::table('technician_reconciliations')->where('employee_id', $employee)->where('event_id', $event->id)->first();
                $this->valid(! $review || ! in_array($review->status, ['paid_history', 'no_agreement', 'not_applicable'], true), 'allocations', 'La conciliación de este evento no permite nuevos pagos.');
                $paid += (int) ($review->historical_paid_cents ?? 0);
                if (isset($data['kind'])) {
                    $complete = $event->status === 'closed' || DB::table('mobile_event_protocols')->where('event_id', $event->id)->where('status', 'closed')->exists() || ($review && in_array($review->status, ['pending', 'partial_history'], true));
                    $this->valid($data['kind'] === 'advance' ? (! $complete && $event->status !== 'cancelled' && \Carbon\CarbonImmutable::parse($event->event_date, config('mobile.event_timezone', 'America/Mexico_City'))->isFuture()) : ($complete || ($event->status === 'cancelled' && $c->cancellation_cents !== null)), 'allocations', 'La selección cambió. Revisa si corresponde a pendientes o a un anticipo.');
                }
                $total = $event->status === 'cancelled' ? (int) ($c->cancellation_cents ?? 0) : (int) $c->base_cents + (int) $c->bonus_cents + (int) $c->allowance_cents + (int) $c->adjustment_cents;
                $this->valid($amount > 0 && $amount <= $total - $paid, 'allocations', 'Cada abono debe ser mayor que $0.00 y no superar el saldo disponible: $'.Fixed::money(max(0, $total - $paid)).' MXN.');
                $items[$c->id] = ['amount_cents' => $amount, 'compensation_version' => $c->version];
                $sum += $amount;
            }
            $this->valid($sum > 0, 'allocations', 'Selecciona al menos un evento e indica el importe.');
            $id = DB::table('technician_payments')->insertGetId(['employee_id' => $employee, 'idempotency_key' => $data['idempotency_key'], 'payload_hash' => $hash, 'amount_cents' => $sum, 'method' => $data['method'], 'paid_on' => $data['paid_on'], 'reference' => $data['reference'] ?? null, 'notes' => $data['notes'] ?? null, 'attachment_path' => $data['attachment_path'] ?? null, 'created_by' => $actor->id, 'created_at' => now(), 'updated_at' => now()]);
            foreach ($items as $c => $values) {
                DB::table('technician_payment_allocations')->insert($values + ['payment_id' => $id, 'compensation_id' => $c]);
            }
            app(AuditService::class)->record($actor->id, 'technician_payment_recorded', 'technician_payment', $id, ['amount_cents' => $sum, 'allocations' => $items]);
            $this->notify($employee, 'Pago registrado', 'Recibiste un pago de $'.Fixed::money($sum).' MXN. Consulta Mis ganancias.', (int) $allocations[0]['event_id']);

            return $id;
        });
    }

    public function reverse(User $actor, int $payment, string $reason): void
    {
        $this->authorize($actor, 'reverse');
        app(InventoryTransaction::class)->run(function () use ($actor, $payment, $reason) {
            $p = DB::table('technician_payments')->where('id', $payment)->lockForUpdate()->firstOrFail();
            if (DB::table('technician_payment_reversals')->where('payment_id', $payment)->exists()) {
                return;
            }
            DB::table('technician_payment_reversals')->insert(['payment_id' => $payment, 'created_by' => $actor->id, 'reason' => $reason, 'created_at' => now()]);
            app(AuditService::class)->record($actor->id, 'technician_payment_reversed', 'technician_payment', $payment, ['reason' => $reason]);
            $event = DB::table('technician_payment_allocations as a')->join('technician_compensations as c', 'c.id', '=', 'a.compensation_id')->where('a.payment_id', $payment)->value('event_id');
            $this->notify($p->employee_id, 'Pago revertido', 'Se registró una reversión. Consulta el historial de Mis ganancias.', (int) $event);
        });
    }

    public function payment(User $actor, int $id, bool $own = false): array
    {
        \Illuminate\Support\Facades\Gate::forUser($actor)->authorize($own ? 'viewOwn' : 'view', \App\Models\TechnicianPayment::findOrFail($id));
        $p = DB::table('technician_payments as p')->join('employees as e', 'e.id', '=', 'p.employee_id')->where('p.id', $id)->select('p.*', 'e.name as employee_name')->firstOrFail();
        if ($own) {
            abort_unless(in_array($p->employee_id, $this->ownEmployeeIds($actor)), 403, 'Este comprobante no te pertenece.');
        } else {
            $this->authorize($actor);
        }
        $allocations = DB::table('technician_payment_allocations as a')->join('technician_compensations as c', 'c.id', '=', 'a.compensation_id')->join('events as e', 'e.id', '=', 'c.event_id')->where('a.payment_id', $id)->get(['c.event_id', 'e.event_date', 'a.amount_cents', 'a.compensation_version']);
        if ($own) {
            abort_unless($allocations->every(fn ($allocation) => app(InventoryAccess::class)->allowsEvent($actor, 'events.view_assigned', (int) $allocation->event_id)), 403);
        }
        $reversal = DB::table('technician_payment_reversals')->where('payment_id', $id)->first();
        if ($own) {
            unset($p->notes, $p->created_by, $p->payload_hash, $p->idempotency_key);
            if ($reversal) {
                unset($reversal->reason, $reversal->created_by);
            }
        }

        return ['payment' => $p, 'allocations' => $allocations, 'reversal' => $reversal];
    }

    private function notify(int $employee, string $title, string $body, int $event): void
    {
        $user = User::find(DB::table('employees')->where('id', $employee)->value('user_id'));
        if ($user) {
            app(MobileNotificationService::class)->earnings($user, $title, $body, $event);
        }
    }

    public function money(mixed $value, string $field, bool $signed = false): int
    {
        $this->valid(is_string($value) && preg_match($signed ? '/^-?\d{1,10}(\.\d{1,2})?$/' : '/^\d{1,10}(\.\d{1,2})?$/', $value), $field, 'Ingresa un importe en MXN entre '.($signed ? '-9999999999.99' : '0.00').' y 9999999999.99, con hasta dos decimales.');
        $negative = str_starts_with($value, '-');
        [$whole, $fraction] = array_pad(explode('.', ltrim($value, '-')), 2, '');
        $cents = (int) $whole * 100 + (int) str_pad($fraction, 2, '0');

        return $negative ? -$cents : $cents;
    }

    private function valid(bool $condition, string $field, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages([$field => $message]);
        }
    }
}
