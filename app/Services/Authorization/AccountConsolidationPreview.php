<?php

namespace App\Services\Authorization;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

/** Read-only inventory of conflicts, never an authorization to merge identities. */
class AccountConsolidationPreview
{
    private function references(string $table, array $columns, int $user, ?array $pending = null): array
    {
        if (! Schema::hasTable($table)) {
            return ['available' => false, 'count' => null];
        }
        $columns = array_values(array_filter($columns, fn ($column) => Schema::hasColumn($table, $column)));
        if (! $columns) {
            return ['available' => false, 'count' => null];
        }
        $query = DB::table($table)->where(function ($q) use ($columns, $user) {
            foreach ($columns as $column) {
                $q->orWhere($column, $user);
            }
        });
        if ($pending && Schema::hasColumn($table, 'status')) {
            $query->whereIn('status', $pending);
        }

        return ['available' => true, 'count' => $query->count()];
    }

    private function inventory(User $user): array
    {
        $employeeIds = DB::table('employees')->where('user_id', $user->id)->pluck('id');
        $clientIds = DB::table('website_customer_links')->where('user_id', $user->id)->pluck('client_id');
        $accounts = DB::table('commercial_members')->where('user_id', $user->id)->pluck('account_id');
        $ledger = DB::table('commercial_ledger')->whereIn('account_id', $accounts)->count();
        $compensations = DB::table('technician_compensations')->whereIn('employee_id', $employeeIds)->count();

        return [
            'employee_ids' => $employeeIds->all(), 'client_ids' => $clientIds->all(),
            'commercial_accounts' => $accounts->count(),
            'shifts' => $this->references('cashier_shifts', ['user_id', 'opened_by'], $user->id, ['open']),
            'custody' => $this->references('event_dispatches', ['technician_id', 'custodian_id'], $user->id),
            'pending_transfers' => $this->references('event_custody_transfers', ['sender_id', 'recipient_id'], $user->id, ['pending']),
            'documents' => $this->references('event_operation_documents', ['generated_by', 'created_by', 'actor_id'], $user->id),
            'attachments' => $this->references('mobile_attachments', ['uploaded_by', 'created_by', 'user_id'], $user->id),
            'pending_drafts' => $this->references('pos_drafts', ['owner_id'], $user->id, ['open', 'pending']),
            'pending_captures' => $this->references('inventory_capture_drafts', ['created_by', 'owner_id', 'user_id'], $user->id, ['draft', 'submitted', 'pending_review']),
            'pending_commercial_operations' => $this->references('commercial_operations', ['created_by'], $user->id, ['draft', 'submitted']),
            'financial_review' => ['commercial_ledger_entries' => $ledger, 'technician_agreements' => $compensations, 'required' => $ledger > 0 || $compensations > 0 || $clientIds->isNotEmpty(),
                'note' => 'Conciliar saldos, cobros y pagos en su módulo; no se calculan ni transfieren importes en esta vista.'],
        ];
    }

    public function inspect(User $actor, array $input): array
    {
        app(AuthorizationService::class)->authorize($actor, 'users.view');
        $data = Validator::make($input, ['source_id' => ['required', 'integer', 'exists:users,id', 'different:target_id'], 'target_id' => ['required', 'integer', 'exists:users,id'],
            'classification' => ['required', 'in:same_person,shared,uncertain'], 'identity_evidence' => ['required_if:classification,same_person', 'nullable', 'string', 'min:10', 'max:1000']])->validate();
        $source = User::findOrFail($data['source_id']);
        $target = User::findOrFail($data['target_id']);
        app(AuthorizationAdmin::class)->assertCanManage($actor, $source);
        app(AuthorizationAdmin::class)->assertCanManage($actor, $target);
        $left = $this->inventory($source);
        $right = $this->inventory($target);
        $conflicts = [];
        foreach (['employee_ids' => 'Vínculos laborales', 'client_ids' => 'Vínculos de cliente'] as $key => $label) {
            if ($left[$key] && $right[$key] && $left[$key] !== $right[$key]) {
                $conflicts[] = $label.': existen registros distintos; requieren revisión humana.';
            }
        }
        foreach (['custody' => 'Custodia y entregas', 'pending_transfers' => 'Transferencias pendientes', 'documents' => 'Documentos históricos', 'attachments' => 'Evidencias históricas', 'pending_drafts' => 'Carritos abiertos', 'pending_captures' => 'Capturas pendientes', 'pending_commercial_operations' => 'Operaciones comerciales pendientes'] as $key => $label) {
            if (($left[$key]['count'] ?? 0) + ($right[$key]['count'] ?? 0) > 0) {
                $conflicts[] = $label.': conciliar referencias, estado y autoría antes de proponer un traslado.';
            }
        }
        if ($left['financial_review']['required'] || $right['financial_review']['required']) {
            $conflicts[] = 'Saldos y pagos: requieren conciliación; no se acumulan automáticamente.';
        }
        if (! $left['shifts']['available'] || ! $right['shifts']['available']) {
            $conflicts[] = 'Turnos: no existe un registro compatible en este esquema; comprobar manualmente. No equivale a cero turnos.';
        }

        return ['source' => ['id' => $source->id, 'name' => $source->name, 'references' => $left], 'target' => ['id' => $target->id, 'name' => $target->name, 'references' => $right],
            'classification' => $data['classification'], 'conflicts' => $conflicts, 'can_execute' => false,
            'decision' => match ($data['classification']) {
                'shared' => 'Cuenta compartida: crear cuentas personales independientes para cada familiar. Nunca fusionarla con una persona.',
                'uncertain' => 'Identidad incierta: mantener ambas cuentas y no proponer una fusión.',
                default => 'Misma persona declarada por el administrador: revisar evidencia y conflictos. La ejecución pertenece a fase 9; ambas cuentas se conservan.',
            }];
    }
}
