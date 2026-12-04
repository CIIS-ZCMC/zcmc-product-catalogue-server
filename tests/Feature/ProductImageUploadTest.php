<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Category;
use App\Models\InternalCategory;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductImageUploadTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private InternalCategory $office;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'is_admin' => true,
            'email' => 'admin@zcmc.gov.ph',
        ]);
        Sanctum::actingAs($this->admin);

        $this->office = InternalCategory::create([
            'name' => 'Office Supply',
            'code' => 'OF-SUP',
        ]);

        $this->category = Category::create([
            'key' => 14111507,
            'code' => '14111507',
            'title' => 'Paper products',
            'level' => 3,
        ]);
    }

    public function test_authenticated_user_can_upload_product_image_to_configured_disk(): void
    {
        config(['filesystems.default' => 's3']);
        Storage::fake('s3');

        $file = UploadedFile::fake()->image('bond-paper.jpg', 400, 300);

        $response = $this->postJson('/api/products/upload-image', [
            'file' => $file,
        ]);

        $response->assertOk()
            ->assertJsonStructure(['message', 'file_path', 'file_url', 'original_filename'])
            ->assertJsonPath('original_filename', 'bond-paper.jpg');

        $path = $response->json('file_path');
        $this->assertStringStartsWith('product_images/', $path);
        Storage::disk('s3')->assertExists($path);
        $this->assertSame(url('/api/files/'.$path), $response->json('file_url'));

        $this->get('/api/files/'.$path)->assertOk();

        $log = ActivityLog::where('action', 'IMAGE_UPLOADED')->latest('id')->first();
        $this->assertNotNull($log);
        $this->assertSame($path, $log->new_values['file_path'] ?? null);
    }

    public function test_upload_image_rejects_non_image_files(): void
    {
        config(['filesystems.default' => 's3']);
        Storage::fake('s3');

        $pdf = UploadedFile::fake()->create('datasheet.pdf', 200, 'application/pdf');

        $this->postJson('/api/products/upload-image', [
            'file' => $pdf,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['file']);
    }

    public function test_can_create_update_and_clear_product_image_path(): void
    {
        $disk = config('filesystems.default', 's3');
        Storage::fake($disk);

        $createRes = $this->postJson('/api/products', [
            'noun' => 'PAPER',
            'type' => 'BOND',
            'category_key' => $this->category->key,
            'internal_category_id' => $this->office->id,
            'bizbox_item_code' => 'BB-IMG-001',
            'uom' => 'Ream',
            'unit_price' => 210.00,
            'image_path' => 'product_images/initial.jpg',
        ]);

        $expectedUrl = url('/api/files/product_images/initial.jpg');

        $createRes->assertCreated()
            ->assertJsonPath('product.image_path', 'product_images/initial.jpg')
            ->assertJsonPath('product.image_url', $expectedUrl);

        $productId = $createRes->json('product.id');

        $this->getJson("/api/products/{$productId}")
            ->assertOk()
            ->assertJsonPath('product.image_path', 'product_images/initial.jpg')
            ->assertJsonPath('product.image_url', $expectedUrl);

        $updateRes = $this->putJson("/api/products/{$productId}", [
            'noun' => 'PAPER',
            'bizbox_item_code' => 'BB-IMG-001',
            'uom' => 'Ream',
            'image_path' => 'product_images/updated.png',
        ]);

        $updateRes->assertOk()
            ->assertJsonPath('product.image_path', 'product_images/updated.png');

        $log = ActivityLog::where('entity_id', $productId)
            ->where('action', 'UPDATED')
            ->latest('id')
            ->first();
        $this->assertNotNull($log);
        $this->assertSame('product_images/initial.jpg', $log->old_values['image_path'] ?? null);
        $this->assertSame('product_images/updated.png', $log->new_values['image_path'] ?? null);

        // Clearing image_path sets image_url back to null
        $clearRes = $this->putJson("/api/products/{$productId}", [
            'noun' => 'PAPER',
            'bizbox_item_code' => 'BB-IMG-001',
            'uom' => 'Ream',
            'image_path' => null,
        ]);

        $clearRes->assertOk()
            ->assertJsonPath('product.image_path', null)
            ->assertJsonPath('product.image_url', null);

        $this->assertSame(1, Product::whereKey($productId)->whereNull('image_path')->count());
    }

    public function test_serve_file_works_on_local_disk_and_blocks_disallowed_paths(): void
    {
        config(['filesystems.default' => 'local']);
        Storage::fake('local');

        $file = UploadedFile::fake()->image('local-photo.png', 200, 200);
        $uploadRes = $this->postJson('/api/products/upload-image', ['file' => $file])->assertOk();
        $path = $uploadRes->json('file_path');

        $this->get('/api/files/'.$path)->assertOk();

        Storage::disk('local')->put('secrets/private.txt', 'secret');
        $this->get('/api/files/secrets/private.txt')->assertNotFound();
        $this->get('/api/files/tech_specs/../secrets/private.txt')->assertNotFound();
    }
}
