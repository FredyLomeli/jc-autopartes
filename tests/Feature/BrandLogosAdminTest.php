<?php

namespace Tests\Feature;

use App\Models\BrandLogo;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BrandLogosAdminTest extends TestCase
{
    use RefreshDatabase;

    private function createAdmin(): User
    {
        return User::query()->create([
            'name' => 'Admin Marcas',
            'email' => 'marcas@jcautopartes.test',
            'password' => bcrypt('secret'),
            'role' => 'admin',
        ]);
    }

    public function test_admin_can_crud_reorder_and_replace_brand_logo_files(): void
    {
        Storage::fake('public');
        $admin = $this->createAdmin();

        // 1. Alta de primer logotipo
        $file1 = UploadedFile::fake()->image('nissan.png', 200, 100);
        $this->actingAs($admin)
            ->post('/admin/marcas', [
                'name' => 'Nissan',
                'filter_brand' => 'Nissan',
                'logo' => $file1,
                'is_active' => true,
            ])
            ->assertRedirect();

        $nissan = BrandLogo::query()->where('name', 'Nissan')->firstOrFail();
        $originalPath = $nissan->logo_path;
        Storage::disk('public')->assertExists($originalPath);
        $this->assertSame(1, $nissan->order);
        $this->assertTrue($nissan->is_active);

        // 2. Alta de segundo logotipo
        $file2 = UploadedFile::fake()->image('toyota.png', 200, 100);
        $this->actingAs($admin)
            ->post('/admin/marcas', [
                'name' => 'Toyota',
                'logo' => $file2,
                'is_active' => true,
            ])
            ->assertRedirect();

        $toyota = BrandLogo::query()->where('name', 'Toyota')->firstOrFail();
        $this->assertSame('Toyota', $toyota->filter_brand);
        $this->assertSame(2, $toyota->order);

        // 3. Reordenar Toyota arriba
        $this->actingAs($admin)
            ->post("/admin/marcas/{$toyota->id}/reordenar", ['direction' => 'up'])
            ->assertRedirect();

        $this->assertSame(1, $toyota->fresh()->order);
        $this->assertSame(2, $nissan->fresh()->order);

        // 4. Editar Nissan y reemplazar imagen: debe eliminar la anterior
        $newFile = UploadedFile::fake()->image('nissan-new.webp', 220, 120);
        $this->actingAs($admin)
            ->put("/admin/marcas/{$nissan->id}", [
                'name' => 'Nissan Oficial',
                'filter_brand' => 'Nissan',
                'logo' => $newFile,
                'is_active' => false,
            ])
            ->assertRedirect();

        $nissan->refresh();
        Storage::disk('public')->assertMissing($originalPath);
        Storage::disk('public')->assertExists($nissan->logo_path);
        $this->assertFalse($nissan->is_active);

        // 5. Eliminar Toyota: debe borrar el archivo físico
        $toyotaPath = $toyota->logo_path;
        $this->actingAs($admin)
            ->delete("/admin/marcas/{$toyota->id}")
            ->assertRedirect();

        $this->assertDatabaseMissing('brand_logos', ['id' => $toyota->id]);
        Storage::disk('public')->assertMissing($toyotaPath);
    }

    public function test_home_renders_only_active_brand_logos_in_order_when_present(): void
    {
        Storage::fake('public');

        BrandLogo::query()->create([
            'name' => 'KIA Motors',
            'filter_brand' => 'KIA',
            'logo_path' => 'brand-logos/kia.png',
            'order' => 2,
            'is_active' => true,
        ]);

        BrandLogo::query()->create([
            'name' => 'Mazda Oficial',
            'filter_brand' => 'Mazda',
            'logo_path' => 'brand-logos/mazda.png',
            'order' => 1,
            'is_active' => true,
        ]);

        BrandLogo::query()->create([
            'name' => 'Saab Oculta',
            'filter_brand' => 'Saab',
            'logo_path' => 'brand-logos/saab.png',
            'order' => 3,
            'is_active' => false,
        ]);

        $response = $this->get('/');
        $response->assertOk();
        $response->assertSeeInOrder(['Mazda Oficial', 'KIA Motors']);
        $response->assertDontSee('Saab Oculta');
        $response->assertSee(route('catalog.index', ['brand' => 'KIA']), false);
        // Al haber logotipos activos propios, ya no muestra emblemas de respaldo que no estén cargados
        $response->assertDontSee('Peugeot');
    }

    public function test_admin_index_receives_inventory_brands_including_zero_stock(): void
    {
        $admin = $this->createAdmin();

        Product::query()->create([
            'sku' => 'JC-BR-1',
            'title' => 'Espejo Mitsubishi L200',
            'slug' => 'espejo-mitsubishi-l200',
            'category' => 'Carrocería',
            'vehicle_brand' => 'Mitsubishi',
            'vehicle_model' => 'L200',
            'year_start' => 2018,
            'year_end' => 2022,
            'condition' => 'A',
            'price' => 950.00,
            'stock' => 0,
            'weight_kg' => 1.5,
            'height_cm' => 15,
            'width_cm' => 15,
            'length_cm' => 20,
            'status' => 'published',
        ]);

        $response = $this->actingAs($admin)->get('/admin/marcas');
        $response->assertOk();
        $response->assertSee('Mitsubishi');
    }
}
