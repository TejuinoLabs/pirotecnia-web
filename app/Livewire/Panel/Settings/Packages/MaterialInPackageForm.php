<?php

namespace App\Livewire\Panel\Settings\Packages;

use App\Models\Package;
use App\Models\Product;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithoutUrlPagination;
use Livewire\WithPagination;

class MaterialInPackageForm extends Component
{
    public function boot(): void { abort_unless(auth()->check(),403); app(\App\Services\Inventory\InventoryAccess::class)->authorize(auth()->user(),'packages.manage'); }

    use WithoutUrlPagination, WithPagination;

    public $package;

    public $materials;

    public $material_id;

    public $quantity = 1;

    public $perPage = 10;

    public $type = '';

    public $shot = 0;

    public $caliber = '';

    public $shots = [];

    public $calibers = [];

    public $price = 0;

    public function updatedPrice($value) {}

    public function updatedShot($value)
    {
        $this->updateMaterials();
    }

    public function updatedCaliber($value)
    {
        $this->updateMaterials();
    }

    public function updatedType($value)
    {
        $this->updateMaterials();

    }

    private function updateMaterials()
    {
        $this->materials = Product::where('product_role_id', '!=', 3)->orderBy('name', 'ASC')->when($this->type, function ($query) {
            return app(\App\Services\Products\ProductSearch::class)->apply($query, $this->type);
        })->when($this->shot > 0, function ($query) {
            return $query->where('shots', $this->shot);
        })->when($this->caliber, function ($query) {
            return $query->where('caliber', $this->caliber);
        })->orderBy('name', 'ASC')->get();

        $this->shots = Product::where('product_role_id', '!=', 3)->pluck('shots')->unique()->sort();
        $this->calibers = Product::where('product_role_id', '!=', 3)->where('caliber', '!=', '')->pluck('caliber')->unique()->sort();

    }

    public function rendered()
    {
        if ($this->type == 'cake') {
            $this->dispatch('selectCake', minPrice: 100, maxPrice: 1000);
        }
    }

    public function mount($package = null)
    {
        $this->materials = Product::where('product_role_id', '!=', 3)->orderBy('name', 'ASC')->get();
        $this->package = $package;
    }

    public function render()
    {
        $materialsInPackage = null;
        if ($this->package != null) {
            $materialsInPackage = $this->package->materials()->orderBy('name', 'ASC')->paginate($this->perPage);
        }

        return view('livewire.panel.settings.packages.material-in-package-form', [
            'package' => $this->package,
            'materialsInPackage' => $materialsInPackage,
        ]);
    }

    public function save()
    {
        $this->validate([
            'material_id' => 'required|exists:products,id',
            'quantity' => 'required|numeric|min:1',
        ]);

        if (! $this->package) {
            return;
        }

        // if exists update, else create
        if ($this->package->materials->contains($this->material_id)) {
            $newQuantity = $this->package->materials->find($this->material_id)->pivot->quantity + $this->quantity;
            $this->package->materials()->updateExistingPivot($this->material_id, ['quantity' => $newQuantity]);
        } else {
            $this->package->materials()->attach($this->material_id, ['quantity' => $this->quantity, 'price' => 0]);
        }
        $this->package->load('materials');
        $this->reset(['material_id', 'quantity']);
    }

    #[On('deleteMaterial')]
    public function deleteMaterial($materialId)
    {
        $this->package->materials()->detach($materialId);
        $this->package->load('materials');
    }

    #[On('packageCreated')]
    public function packageCreated($package)
    {
        $this->package = Package::findOrFail($package['id']);
        $this->package->load('materials');
    }

    public function removeMaterial($material_id)
    {
        // show alert to confirm
        $material = $this->materials->where('id', $material_id)->first();
        $this->dispatch('confirmDeleteMaterial', name: $material->name, id: $material_id);
    }

    public function nextTab()
    {
        $this->dispatch('nextToequipments');
    }
}
