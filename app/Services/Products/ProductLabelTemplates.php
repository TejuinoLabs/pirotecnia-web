<?php

namespace App\Services\Products;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class ProductLabelTemplates
{
    public function all(User $actor): array
    {
        app(ProductLabelService::class)->authorize($actor);

        return DB::table('product_label_templates')->where('user_id', $actor->id)->orderBy('name')->get(['id', 'name', 'configuration', 'revision'])->map(fn ($row) => ['id' => $row->id, 'name' => $row->name, 'configuration' => json_decode($row->configuration, true, flags: JSON_THROW_ON_ERROR), 'revision' => (int) $row->revision])->all();
    }

    public function save(User $actor, array $input, ?string $id = null): array
    {
        app(ProductLabelService::class)->authorize($actor);
        $data = Validator::make($input, ['name' => ['required', 'string', 'max:80'], 'configuration' => ['required', 'array'], 'revision' => [$id ? 'required' : 'sometimes', 'integer', 'min:1']])->validate();
        $config = app(ProductLabelLayout::class)->configuration($data['configuration']);

        return DB::transaction(function () use ($actor, $data, $config, $id) {
            DB::table('users')->where('id', $actor->id)->lockForUpdate()->first();
            $old = $id ? DB::table('product_label_templates')->where('user_id', $actor->id)->where('id', $id)->lockForUpdate()->first() : null;
            if ($id) {
                abort_unless($old, 404);
                abort_unless((int) $old->revision === (int) $data['revision'], 409, 'La plantilla cambió. Recarga antes de guardar.');
            } else {
                abort_if(DB::table('product_label_templates')->where('user_id', $actor->id)->count() >= 30, 422, 'Puedes guardar hasta 30 plantillas personales.');
            }
            $id ??= (string) Str::uuid();
            $revision = ($old->revision ?? 0) + 1;
            DB::table('product_label_templates')->updateOrInsert(['id' => $id], ['user_id' => $actor->id, 'name' => $data['name'], 'configuration' => json_encode($config, JSON_THROW_ON_ERROR), 'revision' => $revision, 'created_at' => $old->created_at ?? now(), 'updated_at' => now()]);
            app(\App\Services\Inventory\AuditService::class)->record($actor->id, 'label_template_saved', 'label_template', 0, ['id' => $id, 'revision' => $revision]);

            return ['id' => $id, 'name' => $data['name'], 'configuration' => $config, 'revision' => $revision];
        });
    }

    public function delete(User $actor, string $id, int $revision): void
    {
        app(ProductLabelService::class)->authorize($actor);
        DB::transaction(function () use ($actor, $id, $revision) {
            $row = DB::table('product_label_templates')->where('user_id', $actor->id)->where('id', $id)->lockForUpdate()->first();
            abort_unless($row, 404);
            abort_unless((int) $row->revision === $revision, 409, 'La plantilla cambió. Recarga antes de eliminar.');
            DB::table('product_label_templates')->where('id', $id)->delete();
            app(\App\Services\Inventory\AuditService::class)->record($actor->id,'label_template_deleted','label_template',0,['id' => $id, 'revision' => $revision]);
        });
    }
}
