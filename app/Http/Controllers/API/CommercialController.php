<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\User;
use App\Services\Commercial\AccountService;
use App\Services\Commercial\CommercialAccess;
use App\Services\Commercial\CommercialCaptureService;
use App\Services\Commercial\OperationService;
use App\Services\Commercial\StatementService;
use App\Services\IntelligentInventory\CaptureMedia;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class CommercialController extends Controller
{
    public function __construct(private CommercialAccess $access, private OperationService $ops, private StatementService $statements) {}

    public function index(Request $r)
    {
        $f = $r->validate(['q' => ['nullable', 'string', 'max:255'], 'type' => ['nullable', 'in:distributor,stand'], 'active' => ['nullable', 'boolean'], 'page' => ['nullable', 'integer', 'min:1']]);
        $visible = $this->access->accounts($r->user());
        $query = clone $visible;
        if ($r->filled('q')) {
            $query->where('name', 'like', '%'.$f['q'].'%');
        }
        if ($r->filled('type')) {
            $query->where('type', $f['type']);
        }
        if ($r->has('active')) {
            $query->where('active', $f['active']);
        }
        $ids = (clone $visible)->select('id');
        $ledger = DB::table('commercial_ledger')->whereIn('account_id', clone $ids)->selectRaw('account_id, SUM(amount_cents) as balance')->groupBy('account_id')->get();
        $values = DB::table('commercial_lines as l')->join('commercial_operations as o', 'o.id', '=', 'l.operation_id')->whereIn('o.account_id', clone $ids)->whereNotNull('o.confirmed_at')->whereIn('o.type', ['delivery', 'sale', 'return'])->selectRaw('o.type, SUM(l.amount_cents) as total')->groupBy('o.type')->pluck('total', 'type');
        $operations = DB::table('commercial_operations')->whereIn('account_id', clone $ids);

        return response()->json(['data' => ['accounts' => $query->orderBy('name')->paginate(15)->through(function ($a) use ($r) {
            $s = $this->statements->statement($a->id, $r->user());

            return (array) $a + ['summary' => collect($s)->except(['account', 'custody', 'timeline'])->all(), 'last_operation_at' => DB::table('commercial_operations')->where('account_id', $a->id)->max('updated_at')];
        }),
            'totals' => ['distributors' => (clone $visible)->where('type', 'distributor')->where('active', true)->count(), 'stands' => (clone $visible)->where('type', 'stand')->where('active', true)->count(), 'due_cents' => (int) $ledger->sum(fn ($l) => max(0, (int) $l->balance)),
                'custody_cents' => (int) ($values['delivery'] ?? 0) - (int) ($values['sale'] ?? 0) - (int) ($values['return'] ?? 0),
                'paid_cents' => (int) (clone $operations)->where('type', 'payment')->whereNotNull('confirmed_at')->sum('amount_cents') - (int) (clone $operations)->where('type', 'payment_reversal')->whereNotNull('confirmed_at')->sum('amount_cents'),
                'pending_payments_cents' => (int) (clone $operations)->where('type', 'payment')->where('status', 'pending')->sum('amount_cents'), 'pending_returns' => (clone $operations)->where('type', 'return')->where('status', 'pending')->count(), 'incidents' => (clone $operations)->where('requires_resolution', true)->whereNull('resolved_at')->whereNotIn('status', ['cancelled', 'rejected'])->count()],
            'can_manage' => $this->access->staff($r->user(), 'manage')]]);
    }

    public function context(Request $r)
    {
        $r->validate(['q' => ['nullable', 'string', 'max:255'], 'page' => ['nullable', 'integer', 'min:1']]);
        abort_unless($r->user()->status === 'active', 403);
        $manage = $this->access->staff($r->user(), 'manage');
        $users = $manage ? User::where('status', 'active')->when($r->filled('q'), fn ($q) => $q->where('name', 'like', '%'.$r->input('q').'%'))->orderBy('name')->paginate(50, ['id', 'name']) : null;

        return response()->json(['data' => $this->access->capabilities($r->user()) + ['users' => $users, 'can_manage' => $manage]]);
    }

    public function saveAccount(Request $r, ?int $account = null)
    {
        return response()->json(['data' => app(AccountService::class)->save($r->user(), $r->all(), $account)], $account ? 200 : 201);
    }

    public function member(Request $r, int $account)
    {
        return response()->json(['data' => app(AccountService::class)->member($r->user(), $account, $r->all())]);
    }

    public function show(Request $r, int $account)
    {
        $f = $r->validate(['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'], 'page' => ['nullable', 'integer', 'min:1'], 'type' => ['nullable', 'in:delivery,sale,payment,return,adjustment,receipt,incident,payment_reversal'], 'status' => ['nullable', 'in:draft,pending,confirmed,rejected,reverted,cancelled'], 'folio' => ['nullable', 'string', 'max:50'], 'season' => ['nullable', 'string', 'max:255']]);
        $statement = $this->statements->statement($account, $r->user(), $f);
        $q = DB::table('commercial_operations')->where('account_id', $account);
        foreach (['type', 'status'] as $field) {
            if ($r->filled($field)) {
                $q->where($field, $f[$field]);
            }
        }
        $q->where('business_date', '>=', $statement['from']);
        $q->where('business_date', '<=', $statement['to']);
        if ($r->filled('folio')) {
            $q->where('id', (int) preg_replace('/\D/', '', $f['folio']));
        }

        return response()->json(['data' => ['statement' => $statement, 'operations' => $q->latest('id')->paginate(15)->through(fn ($o) => $this->ops->present($o)),
            'members' => DB::table('commercial_members as m')->join('users as u', 'u.id', '=', 'm.user_id')->where('account_id', $account)->get(['m.*', 'u.name']),
            'cuts' => DB::table('commercial_cuts')->where('account_id', $account)->latest('id')->paginate(15),
            'permissions' => collect(['report', 'receive', 'deliver', 'prices', 'review', 'finance', 'manage'])->mapWithKeys(function ($p) use ($r, $account) {
                try {
                    $this->access->authorize($r->user(), $account, $p);

                    return [$p => true];
                } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                    return [$p => false];
                }
            })->all()]]);
    }

    public function catalog(Request $r, int $account)
    {
        $this->access->account($r->user(), $account);
        $r->validate(['q' => ['nullable', 'string', 'max:255'], 'page' => ['nullable', 'integer', 'min:1']]);
        $products = $this->access->staff($r->user(), 'deliver') ? Product::where('active', true)->where('tracks_inventory', true)->where('tracks_individual_assets', false)->when($r->filled('q'), fn ($q) => $q->where('name', 'like', '%'.$r->input('q').'%'))->orderBy('name')->paginate(50, ['id', 'name', 'unit', 'requires_document_review']) : null;

        return response()->json(['data' => ['products' => $products, 'custody' => $this->statements->custody($account), 'locations' => DB::table('inventory_locations')->where('active', true)->whereIn('type', ['warehouse', 'stand'])->get(['id', 'name'])]]);
    }

    public function create(Request $r, int $account)
    {
        return response()->json(['data' => $this->ops->create($account, $r->user(), $r->all())], 201);
    }

    public function operation(Request $r, int $account, int $operation)
    {
        return response()->json(['data' => $this->ops->present($this->ops->load($account, $operation, $r->user()))]);
    }

    public function save(Request $r, int $account, int $operation)
    {
        $d = $r->validate(['version' => ['required', 'integer', 'min:1'], 'proposal' => ['required', 'array']]);

        return response()->json(['data' => $this->ops->save($account, $operation, $r->user(), $d['version'], $d['proposal'])]);
    }

    public function process(Request $r, int $account, int $operation)
    {
        $d = $r->validate(['version' => ['required', 'integer', 'min:1'], 'correction' => ['nullable', 'string', 'max:12000']]);

        return response()->json(['data' => app(CommercialCaptureService::class)->process($account, $operation, $r->user(), $d['version'], $d['correction'] ?? null)]);
    }

    public function submit(Request $r, int $account, int $operation)
    {
        $d = $r->validate(['version' => ['required', 'integer', 'min:1']]);

        return response()->json(['data' => $this->ops->submit($account, $operation, $r->user(), $d['version'])]);
    }

    public function confirm(Request $r, int $account, int $operation)
    {
        $d = $r->validate(['version' => ['required', 'integer', 'min:1']]);

        return response()->json(['data' => $this->ops->confirm($account, $operation, $r->user(), $d['version'])]);
    }

    public function decision(Request $r, int $account, int $operation, string $action)
    {
        $d = $r->validate(['reason' => ['required', 'string', 'min:5', 'max:2000']]);

        return response()->json(['data' => $this->ops->decide($account, $operation, $r->user(), $action, $d['reason'])]);
    }

    public function apply(Request $r, int $account, int $operation)
    {
        return response()->json(['data' => $this->ops->apply($account, $operation, $r->user(), $r->all())]);
    }

    public function reverse(Request $r, int $account, int $operation)
    {
        return response()->json(['data' => $this->ops->reversePayment($account, $operation, $r->user(), $r->all())]);
    }

    public function upload(Request $r, int $account, int $operation)
    {
        $d = $r->validate(['version' => ['required', 'integer', 'min:1'], 'file' => ['required', 'file']]);

        return response()->json(['data' => app(CaptureMedia::class)->upload($r->file('file'), $d['version'], fn () => $this->ops->draft($this->ops->load($account, $operation, $r->user(), true), $r->user()), fn () => $this->ops->present($this->ops->load($account, $operation, $r->user())))]);
    }

    public function evidence(Request $r, int $account, int $evidence)
    {
        $this->access->account($r->user(), $account);
        $file = DB::table('inventory_capture_evidence as e')->join('commercial_operations as o', 'o.capture_id', '=', 'e.draft_id')->where('e.id', $evidence)->where('o.account_id', $account)->select('e.*')->first();
        abort_unless($file, 404);
        abort_unless(Storage::disk('local')->exists($file->path), 410);

        return Storage::disk('local')->response($file->path, 'comprobante-'.$file->id, ['Content-Type' => $file->mime, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function cut(Request $r, int $account)
    {
        return response()->json(['data' => $this->statements->cut($account, $r->user(), $r->all())]);
    }
}
