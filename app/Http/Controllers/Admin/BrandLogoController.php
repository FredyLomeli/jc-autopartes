<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BrandLogo;
use App\Models\Product;
use App\Services\CatalogService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

class BrandLogoController extends Controller
{
    public function __construct(
        private readonly CatalogService $catalogService,
    ) {}

    public function index(): Response
    {
        $brandLogos = BrandLogo::query()
            ->orderBy('order', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        $inventoryBrands = Product::query()
            ->whereNotNull('vehicle_brand')
            ->where('vehicle_brand', '!=', '')
            ->distinct()
            ->orderBy('vehicle_brand')
            ->pluck('vehicle_brand')
            ->values()
            ->all();

        $catalogBrands = ! empty($inventoryBrands)
            ? $inventoryBrands
            : array_values($this->catalogService->getFilterOptions()['brands'] ?? []);

        return Inertia::render('Admin/BrandLogos/Index', [
            'brandLogos' => $brandLogos,
            'catalogBrands' => $catalogBrands,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'filter_brand' => ['nullable', 'string', 'max:80'],
            'logo' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'is_active' => ['boolean'],
        ], [
            'name.required' => 'Ingresa el nombre visible de la marca.',
            'logo.required' => 'Selecciona la imagen del logotipo.',
            'logo.image' => 'El logotipo debe ser una imagen válida (PNG, JPG o WEBP).',
            'logo.mimes' => 'El logotipo debe ser PNG, JPG o WEBP.',
            'logo.max' => 'El archivo del logotipo no debe superar los 2 MB.',
        ]);

        $logoPath = $request->file('logo')->store('brand-logos', 'public');
        $nextOrder = ((int) BrandLogo::max('order')) + 1;
        $name = trim($validated['name']);
        $filterBrand = trim((string) ($validated['filter_brand'] ?? ''));

        BrandLogo::query()->create([
            'name' => $name,
            'filter_brand' => $filterBrand !== '' ? $filterBrand : $name,
            'logo_path' => $logoPath,
            'order' => $nextOrder,
            'is_active' => $request->boolean('is_active', true),
        ]);

        return back()->with('success', 'Logotipo de marca agregado exitosamente.');
    }

    public function update(Request $request, BrandLogo $brandLogo): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'filter_brand' => ['nullable', 'string', 'max:80'],
            'logo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'is_active' => ['boolean'],
        ], [
            'name.required' => 'Ingresa el nombre visible de la marca.',
            'logo.image' => 'El logotipo debe ser una imagen válida (PNG, JPG o WEBP).',
            'logo.mimes' => 'El logotipo debe ser PNG, JPG o WEBP.',
            'logo.max' => 'El archivo del logotipo no debe superar los 2 MB.',
        ]);

        if ($request->hasFile('logo')) {
            if ($brandLogo->logo_path && Storage::disk('public')->exists($brandLogo->logo_path)) {
                Storage::disk('public')->delete($brandLogo->logo_path);
            }
            $brandLogo->logo_path = $request->file('logo')->store('brand-logos', 'public');
        }

        $name = trim($validated['name']);
        $filterBrand = trim((string) ($validated['filter_brand'] ?? ''));

        $brandLogo->name = $name;
        $brandLogo->filter_brand = $filterBrand !== '' ? $filterBrand : $name;
        $brandLogo->is_active = $request->boolean('is_active', true);
        $brandLogo->save();

        return back()->with('success', 'Logotipo de marca actualizado exitosamente.');
    }

    public function reorder(Request $request, BrandLogo $brandLogo): RedirectResponse
    {
        $direction = $request->validate([
            'direction' => ['required', 'in:up,down'],
        ])['direction'];

        $allLogos = BrandLogo::query()
            ->orderBy('order', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        $currentIndex = $allLogos->search(fn (BrandLogo $item) => $item->id === $brandLogo->id);

        if ($currentIndex === false) {
            return back();
        }

        $targetIndex = $direction === 'up' ? $currentIndex - 1 : $currentIndex + 1;

        if ($targetIndex >= 0 && $targetIndex < $allLogos->count()) {
            $other = $allLogos[$targetIndex];
            $allLogos[$currentIndex] = $other;
            $allLogos[$targetIndex] = $brandLogo;

            foreach ($allLogos->values() as $index => $item) {
                $item->order = $index + 1;
                $item->save();
            }
        }

        return back()->with('success', 'Orden de marcas actualizado.');
    }

    public function destroy(BrandLogo $brandLogo): RedirectResponse
    {
        if ($brandLogo->logo_path && Storage::disk('public')->exists($brandLogo->logo_path)) {
            Storage::disk('public')->delete($brandLogo->logo_path);
        }

        $brandLogo->delete();

        return back()->with('success', 'Logotipo de marca eliminado exitosamente.');
    }
}
