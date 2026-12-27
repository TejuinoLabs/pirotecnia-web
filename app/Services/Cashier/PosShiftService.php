<?php

namespace App\Services\Cashier;

use App\Models\User;
use App\Services\Inventory\AuditService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

/** Cash cuts reference real receipts; this does not create another accounting ledger. */
class PosShiftService
{
    private function ready(): void
    {
        abort_unless(Schema::hasTable('pos_shifts'), 503, 'Falta la migración de cajas y turnos.');
    }

    public function state(User $user): array
    {
        $this->ready();
        $access = app(PosAccess::class);
        $ids = $access->ids($user, 'sales.shift.own');
        $registers = DB::table('pos_registers')->whereIn('location_id', $ids)->where('active', true)->orderBy('name')->get();
        $shift = DB::table('pos_shifts')->where('active_owner', $user->id)->first();

        $manage = $access->ids($user, 'sales.registers.manage');
        $finance = $access->ids($user, 'finance.cash.view');
        $export = array_intersect($finance, $access->ids($user, 'finance.export'));

        return ['required' => $access->scoped($user), 'can_configure_registers' => $manage !== [],
            'registers' => $registers,
            'locations' => DB::table('inventory_locations')->whereIn('id', array_unique([...$ids, ...$manage, ...$finance]))->get(['id', 'name']),
            'export_locations' => DB::table('inventory_locations')->whereIn('id', $export)->get(['id', 'name']),
            'shift' => $shift ? $this->show($user, $shift->id) : null];
    }

    public function registers(User $user, array $input): array
    {
        $this->ready();
        $data = Validator::make($input, ['location_id' => 'required|integer|exists:inventory_locations,id', 'name' => 'required|string|max:100'])->validate();
        abort_unless(app(PosAccess::class)->at($user, 'sales.registers.manage', $data['location_id']), 403);
        $id = DB::table('pos_registers')->where('location_id', $data['location_id'])->where('name', $data['name'])->value('id');
        if (! $id) {
            $id = DB::table('pos_registers')->insertGetId($data + ['created_at' => now(), 'updated_at' => now()]);
        }
        app(AuditService::class)->record($user->id, 'pos_register_configured', 'pos_register', $id, $data);

        return (array) DB::table('pos_registers')->find($id);
    }

    public function open(User $user, array $input): array
    {
        $this->ready();
        $data = Validator::make($input, ['uuid' => 'required|uuid', 'register_id' => 'required|integer|exists:pos_registers,id', 'opening_cents' => 'required|integer|min:0|max:999999999999'])->validate();

        return DB::transaction(function () use ($user, $data) {
            DB::table('users')->where('id', $user->id)->lockForUpdate()->first();
            $register = DB::table('pos_registers')->where('id', $data['register_id'])->lockForUpdate()->first();
            abort_unless($register->active && app(PosAccess::class)->at($user, 'sales.shift.own', $register->location_id), 403);
            $old = DB::table('pos_shifts')->where('uuid', $data['uuid'])->first();
            if ($old) {
                abort_unless($old->owner_id === $user->id && $old->register_id === $register->id && (int) $old->opening_cents === $data['opening_cents'], 409);

                return $this->show($user, $old->id);
            }
            abort_if(DB::table('pos_shifts')->where('active_register', $register->id)->orWhere('active_owner', $user->id)->exists(), 409, 'La caja o el operador ya tiene un turno abierto.');
            $id = DB::table('pos_shifts')->insertGetId($data + ['location_id' => $register->location_id, 'owner_id' => $user->id, 'active_register' => $register->id, 'active_owner' => $user->id, 'opened_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            app(AuditService::class)->record($user->id, 'pos_shift_opened', 'pos_shift', $id, ['location_id' => $register->location_id, 'opening_cents' => $data['opening_cents']]);

            return $this->show($user, $id);
        }, 3);
    }

    public function show(User $user, int $id): array
    {
        $row = DB::table('pos_shifts')->find($id);
        abort_unless($row, 404);
        $permission = $row->owner_id === $user->id ? 'sales.shift.own' : 'finance.cash.view';
        abort_unless(app(PosAccess::class)->at($user, $permission, $row->location_id), 403);
        $cash = (int) DB::table('pos_shift_documents')->where('shift_id', $id)->sum('cash_cents');
        $bank = (int) DB::table('pos_shift_documents')->where('shift_id', $id)->sum('transfer_cents');

        return (array) $row + ['can_validate' => $row->owner_id !== $user->id && $row->status === 'closed' && app(PosAccess::class)->at($user, 'sales.shift.validate', $row->location_id), 'can_reopen' => $row->owner_id !== $user->id && in_array($row->status, ['closed', 'validated'], true) && app(PosAccess::class)->at($user, 'sales.shift.reopen', $row->location_id), 'register_name' => DB::table('pos_registers')->where('id', $row->register_id)->value('name'), 'location_name' => DB::table('inventory_locations')->where('id', $row->location_id)->value('name'), 'cash_cents' => $cash, 'transfer_cents' => $bank, 'mercadopago_point_cents' => Schema::hasColumn('pos_payment_intents', 'payment_channel') ? (int) DB::table('pos_payment_intents')->where('shift_id', $id)->where('payment_channel', 'point')->whereNotNull('applied_at')->sum('amount_cents') : 0, 'mercadopago_qr_cents' => Schema::hasTable('pos_payment_intents') ? (int) DB::table('pos_payment_intents')->where('shift_id',$id)->when(Schema::hasColumn('pos_payment_intents', 'payment_channel'), fn ($q) => $q->where('payment_channel', '!=', 'point'))->whereNotNull('applied_at')->sum('amount_cents') : 0, 'card_cents' => (int) DB::table('pos_shift_documents')->where('shift_id', $id)->sum('card_cents'), 'other_cents' => (int) DB::table('pos_shift_documents')->where('shift_id', $id)->sum('other_cents'), 'expected_now_cents' => (int) $row->opening_cents + $cash, 'difference_cents' => $row->counted_cents === null ? null : (int) $row->counted_cents - (int) $row->expected_cents];
    }

    public function listing(User $user): array
    {
        $this->ready();
        $ids = app(PosAccess::class)->ids($user, 'finance.cash.view');

        return DB::table('pos_shifts')->where(fn ($q) => $q->where('owner_id', $user->id)->orWhereIn('location_id', $ids))->orderByDesc('id')->limit(100)->pluck('id')->map(fn ($id) => $this->show($user, $id))->all();
    }

    public function close(User $user, int $id, array $input): array
    {
        $data = Validator::make($input, ['counted_cents' => 'required|integer|min:0|max:999999999999'])->validate();
        $hint = DB::table('pos_shifts')->find($id);
        abort_unless($hint, 404);

        return DB::transaction(function () use ($user, $id, $data, $hint) {
            DB::table('pos_registers')->where('id', $hint->register_id)->lockForUpdate()->first();
            $row = DB::table('pos_shifts')->where('id', $id)->lockForUpdate()->first();
            abort_unless($row->owner_id === $user->id && app(PosAccess::class)->at($user, 'sales.shift.own', $row->location_id), 403, 'Solo puedes cerrar tu propio turno.');
            if ($row->status !== 'open') {
                abort_unless((int) $row->counted_cents === $data['counted_cents'], 409);

                return $this->show($user, $id);
            }
            $expected = $this->show($user, $id)['expected_now_cents'];
            DB::table('pos_shifts')->where('id', $id)->update($data + ['expected_cents' => $expected, 'closed_at' => now(), 'status' => 'closed', 'active_register' => null, 'active_owner' => null, 'updated_at' => now()]);
            app(AuditService::class)->record($user->id, 'pos_shift_closed', 'pos_shift', $id, $data + ['expected_cents' => $expected]);

            return $this->show($user, $id);
        }, 3);
    }

    public function review(User $user, int $id, array $input): array
    {
        $data = Validator::make($input, ['action' => 'required|in:validate,reopen', 'reason' => 'required|string|min:5|max:2000'])->validate();
        $hint = DB::table('pos_shifts')->find($id);
        abort_unless($hint, 404);

        return DB::transaction(function () use ($user, $id, $data, $hint) {
            DB::table('pos_registers')->where('id', $hint->register_id)->lockForUpdate()->first();
            $row = DB::table('pos_shifts')->where('id', $id)->lockForUpdate()->first();
            abort_if($row->owner_id === $user->id, 403, 'El corte requiere revisión independiente.');
            abort_unless(app(PosAccess::class)->at($user, $data['action'] === 'validate' ? 'sales.shift.validate' : 'sales.shift.reopen', $row->location_id), 403);
            abort_unless(in_array($row->status, ['closed', 'validated']), 409);
            if ($data['action'] === 'reopen') {
                DB::table('users')->where('id', $row->owner_id)->lockForUpdate()->first();
                abort_if(DB::table('pos_shifts')->where('active_register', $row->register_id)->orWhere('active_owner', $row->owner_id)->exists(), 409);
                $values = ['status' => 'open', 'active_register' => $row->register_id, 'active_owner' => $row->owner_id, 'validated_by' => null];
            } else {
                $values = ['status' => 'validated', 'validated_by' => $user->id];
            }
            DB::table('pos_shifts')->where('id', $id)->update($values + ['updated_at' => now()]);
            app(AuditService::class)->record($user->id, 'pos_shift_'.$data['action'], 'pos_shift', $id, $data, ['status' => $row->status, 'counted_cents' => $row->counted_cents, 'expected_cents' => $row->expected_cents]);

            return $this->show($user, $id);
        }, 3);
    }

    public function attach(User $user, int $location, string $kind, int $document, array $receipt): void
    {
        if ($kind !== 'consignment' && ! app(PosAccess::class)->scoped($user) && empty($receipt['payment_shift_id'])) {
            return;
        }
        $this->ready();
        $hint = DB::table('pos_shifts')->where('active_owner', $user->id)->where('location_id', $location)->when(!empty($receipt['payment_shift_id']),fn($q)=>$q->where('id',$receipt['payment_shift_id']))->first();
        abort_unless($hint, 422, 'Abre tu turno en una caja de esta sucursal antes de cobrar.');
        DB::table('pos_registers')->where('id', $hint->register_id)->lockForUpdate()->first();
        $shift = DB::table('pos_shifts')->where('id', $hint->id)->lockForUpdate()->first();
        abort_unless($shift->status === 'open' && $shift->owner_id === $user->id && app(PosAccess::class)->at($user, $kind === 'consignment' ? 'sales.shift.own' : ($kind === 'refund' ? 'sales.return.accept' : 'sales.record_own'), $location), 403);
        $transfer = (int) ($receipt['transfer_received_cents'] ?? 0);
        $amount = (int) $receipt['amount_cents'];
        $other = (int) ($receipt['other_cents'] ?? 0);
        DB::table('pos_shift_documents')->insertOrIgnore(['shift_id' => $shift->id, 'document_type' => $kind, 'document_id' => $document, 'cash_cents' => $amount - $transfer - $other, 'transfer_cents' => $transfer, 'other_cents' => $other, ...($kind === 'consignment' ? ['card_cents' => (int) ($receipt['card_cents'] ?? 0), 'other_cents' => (int) ($receipt['other_cents'] ?? 0)] : []), 'created_at' => now()]);
    }
}
