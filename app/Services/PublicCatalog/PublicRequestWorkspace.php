<?php

namespace App\Services\PublicCatalog;

use App\Models\User;
use App\Services\Cashier\PosAccess as InventoryAccess;
use App\Services\Commercial\Fixed;
use App\Services\Inventory\InventoryData as Data;
use Carbon\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/** Employee-facing projections; all mutations remain in PublicCatalogService. */
class PublicRequestWorkspace
{
    public const LABELS = ['received' => 'Recibida', 'under_review' => 'En revisión', 'pending_information' => 'Pendiente de información', 'confirmed' => 'Revisión confirmada', 'preparing' => 'En preparación', 'ready' => 'Lista para recoger', 'authorized_delivery' => 'Entrega autorizada', 'completed' => 'Completada', 'cancelled' => 'Cancelada', 'rejected' => 'Rechazada'];

    public function date(?string $value): array
    {
        if (! $value) {
            return ['label' => 'Sin fecha', 'relative' => ''];
        }
        $date = Carbon::parse($value, config('app.timezone'))->setTimezone('America/Mexico_City')->locale('es');

        return ['label' => $date->translatedFormat('d M Y · H:i'), 'relative' => $date->diffForHumans()];
    }

    private function notifications(User $actor)
    {
        return DB::table('notifications')->where('notifiable_type', $actor->getMorphClass())->where('notifiable_id', $actor->id)->where('type', 'public_catalog_request');
    }

    public function markRead(User $actor, int $id): void
    {
        app(InventoryAccess::class)->authorize($actor, 'sales.record_own');
        abort_unless(DB::table('public_catalog_requests')->where('id', $id)->exists(), 404);
        foreach ($this->notifications($actor)->whereNull('read_at')->get(['id', 'data']) as $notification) {
            if ((int) (Data::json($notification->data)['request_id'] ?? 0) === $id) {
                $this->notifications($actor)->where('id', $notification->id)->update(['read_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function inbox(User $actor, array $input): array
    {
        app(InventoryAccess::class)->authorize($actor, 'sales.record_own');
        $f = Validator::make($input, ['q' => ['nullable', 'string', 'max:100'], 'group' => ['nullable', 'in:all,new,review,history'], 'status' => ['nullable', 'in:'.implode(',', PublicCatalogService::STATES)], 'unread' => ['nullable', 'boolean'], 'mine' => ['nullable', 'boolean'], 'payment_group' => ['nullable', 'in:all,paid,pending,transfer,cash'], 'page' => ['nullable', 'integer', 'min:1']])->setCustomMessages(\App\Support\SpanishValidation::messages())->setAttributeNames(['q' => 'búsqueda', 'group' => 'bandeja', 'status' => 'estado', 'unread' => 'sin leer', 'mine' => 'mis solicitudes', 'page' => 'página'])->validate();
        $unread = $this->notifications($actor)->whereNull('read_at')->pluck('data')->map(fn ($data) => (int) (Data::json($data)['request_id'] ?? 0))->unique();
        $base = DB::table('public_catalog_requests');
        $counts = $base->clone()->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');
        $q = $base->clone()->leftJoin('users as employee', 'employee.id', '=', 'public_catalog_requests.assigned_to');
        $groups = ['new' => ['received'], 'review' => ['under_review', 'pending_information', 'confirmed', 'preparing', 'ready', 'authorized_delivery'], 'history' => ['completed', 'cancelled', 'rejected']];
        if (isset($groups[$f['group'] ?? ''])) {
            $q->whereIn('public_catalog_requests.status', $groups[$f['group']]);
        }
        if (! empty($f['status'])) {
            $q->where('public_catalog_requests.status', $f['status']);
        }
        if (! empty($f['mine'])) {
            $q->where('assigned_to', $actor->id);
        }
        if (! empty($f['unread'])) {
            $q->whereIn('public_catalog_requests.id', $unread);
        }
        // Methods remain encrypted; classify in a streaming projection, without a second customer index.
        $q->leftJoin('public_request_payments as request_payment', 'request_payment.request_id', '=', 'public_catalog_requests.id')
            ->leftJoin('pos_drafts as request_draft', 'request_draft.id', '=', 'public_catalog_requests.draft_id')
            ->leftJoin('sales as request_sale', 'request_sale.id', '=', 'request_draft.sale_id')
            ->leftJoin('cashier_receipts as request_receipt', 'request_receipt.sale_id', '=', 'request_sale.id');
        $paymentCounts = ['all' => 0, 'paid' => 0, 'pending' => 0, 'transfer' => 0, 'cash' => 0];
        $paymentRows = [];
        $ids = [];
        $needle = Str::lower(Str::ascii(trim($f['q'] ?? '')));
        foreach ($q->clone()->select('public_catalog_requests.id', 'customer', 'reference', 'public_catalog_requests.status', 'request_payment.status as payment_status', 'request_payment.verified_at', 'request_sale.status as sale_status', 'request_receipt.id as receipt_id', 'request_receipt.sale_id as recorded_sale_id', 'request_receipt.receipt as recorded_receipt')->cursor() as $row) {
            $customer = json_decode(Crypt::decryptString($row->customer), true, flags: JSON_THROW_ON_ERROR);
            if ($needle !== '' && ! str_contains(Str::lower(Str::ascii($row->reference.' '.($customer['name'] ?? '').' '.($customer['phone'] ?? ''))), $needle)) {
                continue;
            }
            $recorded = Data::json($row->recorded_receipt);
            if ($row->recorded_sale_id && ($recorded['method'] ?? '') === 'pending') {
                $recorded = app(\App\Services\Cashier\PosSaleReceivableService::class)->receipt((int) $row->recorded_sale_id, $recorded);
            }
            $deferredPending = ($recorded['payment_status'] ?? '') === 'pending';
            $paid = ! $deferredPending && ($row->payment_status !== null ? ($row->payment_status === 'approved' && $row->verified_at && $row->sale_status !== 'cancelled') : ($row->sale_status === 'completed' && $row->receipt_id));
            $pending = ! $paid && ! in_array($row->status, $deferredPending ? ['cancelled', 'rejected'] : ['cancelled', 'rejected', 'completed']) && ! in_array($row->payment_status, ['cancelled', 'refunded']) && $row->sale_status !== 'cancelled';
            $method = $paid && $row->sale_status === 'completed' ? ($recorded['method'] ?? $customer['payment_method'] ?? 'cash') : ($customer['payment_method'] ?? 'cash');
            $matches = ['all' => true, 'paid' => (bool) $paid, 'pending' => $pending, 'transfer' => $method === 'transfer', 'cash' => $method === 'cash'];
            foreach ($matches as $key => $match) {
                if ($match) {
                    $paymentCounts[$key]++;
                }
            }
            $paymentRows[$row->id] = ['payment_state' => $paid ? 'paid' : ($pending ? 'pending' : 'closed'), 'payment_label' => $paid ? 'Pagado' : ($pending ? 'Pendiente de pago' : 'Cerrado'), 'payment_method' => $method];
            if ($matches[$f['payment_group'] ?? 'all']) {
                $ids[] = $row->id;
            }
        }
        $q->whereIntegerInRaw('public_catalog_requests.id', $ids);
        $page = $q->orderByDesc('public_catalog_requests.id')->paginate(20, ['public_catalog_requests.id', 'reference', 'public_catalog_requests.status', 'public_catalog_requests.revision', 'assigned_to', 'customer', 'public_catalog_requests.created_at', 'public_catalog_requests.updated_at', 'draft_id', 'employee.name as employee_name']);
        $page->through(function ($row) use ($unread, $paymentRows) {
            $customer = json_decode(Crypt::decryptString($row->customer), true, flags: JSON_THROW_ON_ERROR);
            unset($row->customer);
            $row->customer_name = $customer['name'] ?? 'Nombre pendiente';
            $row->status_label = self::LABELS[$row->status] ?? 'Estado pendiente de revisión';
            $row->employee_name ??= 'Sin asignar';
            $row->submitted = $this->date($row->created_at);
            $row->unread = $unread->contains($row->id);
            foreach ($paymentRows[$row->id] as $key => $value) {
                $row->$key = $value;
            }

            return $row;
        });

        return ['payment_counts' => $paymentCounts, 'pending' => ($counts['received'] ?? 0) + ($counts['under_review'] ?? 0) + ($counts['pending_information'] ?? 0), 'unread' => $unread->count(), 'counts' => collect($groups)->map(fn ($states) => collect($states)->sum(fn ($s) => $counts[$s] ?? 0))->put('all', $counts->sum()), 'requests' => $page, 'states' => self::LABELS];
    }

    public function employees(User $actor, array $input): array
    {
        app(InventoryAccess::class)->authorize($actor, 'settings.manage');
        $f = Validator::make($input, ['q' => ['nullable', 'string', 'max:100']])->setCustomMessages(\App\Support\SpanishValidation::messages())->setAttributeNames(['q' => 'nombre del empleado'])->validate();

        return User::with(['role', 'roles'])->where('status', 'active')->orderBy('name')->get()->filter(function ($user) use ($f) {
            return app(InventoryAccess::class)->allows($user, 'sales.record_own') && (trim($f['q'] ?? '') === '' || str_contains(Str::lower(Str::ascii($user->name)), Str::lower(Str::ascii(trim($f['q'])))));
        })->take(30)->map(fn ($u) => ['id' => $u->id, 'name' => $u->name, 'roles' => collect([$u->role?->name])->merge($u->roles->pluck('name'))->filter()->unique()->map(fn ($role) => in_array($role, ['root', 'admin']) ? 'Administrador' : (\App\Services\Authorization\PermissionCatalog::profiles()[$role]['label'] ?? $role))->implode(', ')])->values()->all();
    }

    public function decorate(User $actor, array $r): array
    {
        $permissions = app(\App\Services\Authorization\AuthorizationService::class)->effective($actor);
        $manage = in_array('settings.manage', $permissions, true);
        $owner = $r['assigned_to'] === null || (int) $r['assigned_to'] === (int) $actor->id;
        $r['employee_name'] = $r['assigned_to'] ? (User::find($r['assigned_to'])?->name ?? 'Empleado no disponible') : 'Sin asignar';
        $r['status_label'] = self::LABELS[$r['status']] ?? 'Estado pendiente de revisión';
        $r['submitted'] = $this->date($r['created_at']);
        $r['can_manage'] = $manage;
        $r['can_approve_transfer'] = ($r['customer']['payment_method'] ?? '') === 'transfer' && ! $r['payment'] && ! in_array($r['status'], ['completed', 'cancelled', 'rejected']) && in_array('sales.payment.approve', $permissions, true) && \Illuminate\Support\Facades\Schema::hasColumn('public_request_payments', 'provider');
        $r['transfer_total_cents'] = null;
        if ($r['can_approve_transfer']) {
            try {
                $r['transfer_total_cents'] = app(MercadoPagoCheckout::class)->snapshot((object) $r)['amount_cents'];
            } catch (\App\Services\Inventory\InventoryException) {
                $r['can_approve_transfer'] = false;
            }
        }
        $r['can_manage_catalog_families'] = $manage && app(RequestCatalogAccess::class)->available() && app(RequestCatalogAccess::class)->editable((object) $r);
        $r['owns_request'] = $owner;
        $r['closed'] = in_array($r['status'], ['completed', 'cancelled', 'rejected'], true);
        $audits = DB::table('inventory_audits as a')->leftJoin('users as u', 'u.id', '=', 'a.actor_id')->where('entity_type', 'public_catalog_request')->where('entity_id', $r['id'])->orderBy('a.id')->get(['a.id', 'a.action', 'a.new_values', 'a.created_at', 'u.name as actor']);
        $r['activity'] = [['label' => 'Solicitud recibida', 'actor' => 'Cliente', 'date' => $r['submitted'], 'notes' => null]];
        $regulatory = false;
        foreach ($audits as $a) {
            $v = Data::json($a->new_values);
            $regulatory = $a->action === 'public_request_items_updated' ? false : ($regulatory || ($a->action === 'public_request_reviewed' && in_array($v['to'] ?? '', ['confirmed', 'authorized_delivery'], true)));
            $label = match ($a->action) {
                'public_request_items_updated' => 'Productos actualizados',
                'public_request_sale_confirmed' => 'Venta confirmada en el POS',
                'public_request_reviewed' => self::LABELS[$v['to'] ?? ''] ?? 'Revisión registrada',
                'public_request_assigned' => 'Responsable asignado',
                'public_request_prepared' => 'Venta suspendida preparada',
                'public_request_account_recovered' => 'Cuenta recuperada para continuar en el POS',
                'public_delivery_quote_reviewed' => 'Dirección y tarifa revisadas',
                default => 'Actividad registrada',
            };
            $r['activity'][] = ['label' => $label, 'actor' => $a->actor ?? 'Empleado no disponible', 'date' => $this->date($a->created_at), 'notes' => $manage ? ($v['notes'] ?? $v['reason'] ?? null) : null];
        }
        $r['items'] = array_map(function ($line) {
            $name = $line['name'];
            $label = $line['presentation_label'] ?? '';
            if ($label !== '' && str_ends_with($name, ' · '.$label)) {
                $name = substr($name, 0, -strlen(' · '.$label));
            }

            return $line + ['display_name' => $name, 'subtotal' => $line['unit_price'] === null ? null : Fixed::money(Fixed::line(Fixed::parse($line['quantity'], 3), Fixed::parse($line['unit_price']))), 'text_needs_review' => str_contains($name.$label, "\u{FFFD}")];
        }, $r['items']);
        $quote = $r['delivery_quote'];
        $r['checklist'] = [
            ['label' => 'Permisos y condiciones regulatorias', 'state' => $regulatory ? 'completed' : 'pending', 'detail' => $regulatory ? 'Confirmados por una persona autorizada; consulta la actividad.' : 'Requieren confirmación explícita del administrador.'],
            ['label' => 'Precios de los productos', 'state' => collect($r['items'])->contains(fn ($l) => $l['unit_price'] === null) ? 'manual' : 'completed', 'detail' => 'Los precios pendientes requieren revisión; no se sustituyen por otros importes.'],
        ];
        if ($quote) {
            $r['checklist'][] = ['label' => 'Dirección y tarifa', 'state' => ($quote['status'] ?? '') === 'quoted' ? 'completed' : 'manual', 'detail' => ($quote['status'] ?? '') === 'quoted' ? 'Tarifa calculada; no equivale a autorización de transporte.' : 'Falta verificar ubicación o distancia y calcular la tarifa.'];
            $r['checklist'][] = ['label' => 'Transporte, mercancía y destino', 'state' => ($quote['authorized'] ?? false) ? 'completed' : 'pending', 'detail' => 'La entrega requiere autorización independiente y explícita.'];
        }
        if (collect($r['items'])->contains('text_needs_review', true)) {
            $r['checklist'][] = ['label' => 'Nombre del producto', 'state' => 'failed', 'detail' => 'El texto de origen contiene caracteres dañados. Solicita corrección autorizada; el registro histórico se conserva.'];
        }
        $actions = ['under_review' => $r['status'] === 'received' ? 'Tomar para revisión' : 'Retomar revisión', 'pending_information' => 'Solicitar información', 'confirmed' => 'Confirmar revisión', 'preparing' => 'Iniciar preparación', 'ready' => 'Marcar lista', 'authorized_delivery' => 'Autorizar entrega', 'completed' => 'Confirmar venta en POS', 'cancelled' => 'Cancelar solicitud', 'rejected' => 'Rechazar solicitud'];
        $r['actions'] = [];
        foreach (PublicCatalogService::TRANSITIONS[$r['status']] ?? [] as $target) {
            if ($target === 'authorized_delivery' && ! $quote) {
                continue;
            }
            $reason = ! $owner && ! ($target === 'cancelled' && $manage) ? 'Otra persona está atendiendo esta solicitud. Solicita una reasignación al administrador.' : '';
            if (in_array($target, ['confirmed', 'authorized_delivery']) && ! $manage) {
                $reason = 'Requiere autorización del administrador.';
            }
            if ($target === 'authorized_delivery' && (! in_array('inventory.dispatch', $permissions, true) || ($quote['status'] ?? '') !== 'quoted' || ! app(PublicCatalogService::class)->settings()['delivery_enabled'])) {
                $reason = 'Requiere permiso de despacho, tarifa calculada y servicio de entrega habilitado.';
            }
            $r['actions'][] = ['status' => $target, 'label' => $actions[$target], 'reason' => $reason, 'secondary' => in_array($target, ['cancelled', 'rejected', 'pending_information'])];
        }
        $r['can_assign'] = $manage && ! $r['closed'];
        $r['can_review_delivery'] = $manage && (int) $r['assigned_to'] === (int) $actor->id && $quote && ! in_array($r['status'], ['authorized_delivery', 'completed', 'cancelled', 'rejected']);
        $r['can_edit_items'] = $owner && ! $r['draft_id'] && in_array($r['status'], ['received', 'under_review', 'pending_information', 'confirmed', 'preparing', 'ready']);
        $draft = $r['draft_id'] ? DB::table('pos_drafts')->where('id', $r['draft_id'])->first() : null;
        $r['sale_confirmed'] = $draft?->status === 'confirmed';
        if ($r['sale_confirmed']) {
            $r['can_approve_transfer'] = false;
            foreach ($r['actions'] as &$action) {
                if ($action['status'] === 'cancelled') {
                    $action['reason'] = 'La solicitud tiene una venta confirmada. La cancelación de la venta se gestiona desde el POS.';
                }
                if ($action['status'] === 'completed') {
                    $action['label'] = 'Completar pedido';
                }
            }
            unset($action);
        }
        $r['can_prepare'] = (int) $r['assigned_to'] === (int) $actor->id && in_array($r['status'], ['confirmed', 'preparing', 'ready', 'authorized_delivery', 'completed']) && in_array('prices.view', $permissions, true);
        if (! $manage) {
            unset($r['review_notes'], $r['delivery_quote']['configuration'], $r['delivery_quote']['destination'], $r['delivery_quote']['reason'], $r['delivery_quote']['reviewed_by']);
        }

        return $r;
    }
}
