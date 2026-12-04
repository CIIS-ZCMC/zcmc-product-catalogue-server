<?php

namespace Tests\Feature;

use App\Models\ApiClient;
use App\Models\Category;
use App\Models\InternalCategory;
use App\Models\ItemUnit;
use App\Models\Product;
use App\Models\ProductPriceHistory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ExternalRestApiTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $encoder;

    private InternalCategory $office;

    private InternalCategory $medical;

    private Category $segment;

    private Category $commodityPaper;

    private Category $commodityGloves;

    private Product $productWithImage;

    private Product $productWithoutImage;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(config('filesystems.default', 's3'));

        $this->admin = User::factory()->create([
            'is_admin' => true,
            'email' => 'admin@zcmc.gov.ph',
        ]);
        $this->encoder = User::factory()->create([
            'is_admin' => false,
            'email' => 'encoder@zcmc.gov.ph',
        ]);

        $this->office = InternalCategory::create(['name' => 'Office Supply', 'code' => 'OF-SUP']);
        $this->medical = InternalCategory::create(['name' => 'Medical Supply', 'code' => 'ME-SUP']);

        $this->segment = Category::create([
            'key' => 14000000,
            'code' => '14000000',
            'title' => 'Paper Materials and Products',
        ]);
        $this->commodityPaper = Category::create([
            'key' => 14111507,
            'parent_key' => 14000000,
            'code' => '14111507',
            'title' => 'Printer or copier paper',
        ]);
        $this->commodityGloves = Category::create([
            'key' => 42132203,
            'code' => '42132203',
            'title' => 'Medical exam gloves',
        ]);

        ItemUnit::create(['name' => 'Ream', 'code' => 'RM']);
        ItemUnit::create(['name' => 'Box', 'code' => 'BX']);

        $this->productWithImage = Product::create([
            'category_key' => $this->commodityPaper->key,
            'internal_category_id' => $this->office->id,
            'erp_item_code' => '14111507-OF-SUP-01',
            'bizbox_item_code' => 'BZ-OFC-001',
            'philgeps_code' => '14111507-PP-M01',
            'stock_card_number' => 'SC-1001',
            'unspsc_code' => '14111507',
            'noun' => 'PAPER',
            'type' => 'BOND',
            'size' => 'A4',
            'item_description' => 'PAPER, BOND, A4',
            'uom' => 'Ream',
            'unit_price' => 235.50,
            'image_path' => 'product_images/paper.jpg',
        ]);

        ProductPriceHistory::create([
            'product_id' => $this->productWithImage->id,
            'old_price' => 210.00,
            'new_price' => 235.50,
            'price_change' => 25.50,
            'percentage_change' => 12.14,
            'reason' => 'Supplier contract renewal',
            'changed_by' => 'Admin User',
            'effective_date' => now()->subDay(),
        ]);

        $this->productWithoutImage = Product::create([
            'category_key' => $this->commodityGloves->key,
            'internal_category_id' => $this->medical->id,
            'erp_item_code' => '42132203-ME-SUP-01',
            'bizbox_item_code' => 'BZ-MED-001',
            'philgeps_code' => '42132203-GLV-M',
            'stock_card_number' => 'SC-2002',
            'unspsc_code' => '42132203',
            'noun' => 'GLOVES',
            'type' => 'EXAMINATION',
            'item_description' => 'GLOVES, EXAMINATION, NITRILE',
            'uom' => 'Box',
            'unit_price' => 180.00,
            'image_path' => null,
        ]);
    }

    public function test_public_health_and_openapi_endpoints_are_accessible_without_key(): void
    {
        $this->getJson('/api/v1/health')
            ->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('api_version', 'v1');

        $spec = $this->getJson('/api/v1/openapi.json');
        $spec->assertOk()
            ->assertJsonPath('openapi', '3.0.3')
            ->assertJsonStructure([
                'openapi',
                'info' => ['title', 'version'],
                'components' => ['securitySchemes' => ['ApiKeyAuth', 'BearerAuth']],
                'paths' => ['/products', '/products/lookup', '/products/{id}', '/internal-categories'],
            ]);
    }

    public function test_only_admins_can_manage_api_clients_and_keys_are_hashed(): void
    {
        $this->getJson('/api/api-clients')->assertStatus(401);

        Sanctum::actingAs($this->encoder);
        $this->getJson('/api/api-clients')->assertStatus(403);
        $this->postJson('/api/api-clients', ['name' => 'Unauthorized System'])->assertStatus(403);

        Sanctum::actingAs($this->admin);
        $createRes = $this->postJson('/api/api-clients', [
            'name' => 'PPMP System',
            'system_code' => 'ppmp-sys',
            'description' => 'Hospital procurement planning system',
            'rate_limit_per_minute' => 60,
        ]);

        $createRes->assertCreated()
            ->assertJsonPath('client.name', 'PPMP System')
            ->assertJsonPath('client.system_code', 'PPMP-SYS')
            ->assertJsonPath('client.is_active', true);

        $plainKey = $createRes->json('plain_text_key');
        $this->assertStringStartsWith('zcmc_api_', $plainKey);
        $this->assertArrayNotHasKey('key_hash', $createRes->json('client'));

        $clientId = $createRes->json('client.id');

        // Listing should also never reveal key_hash
        $listRes = $this->getJson('/api/api-clients')->assertOk();
        $this->assertCount(1, $listRes->json('data'));
        $this->assertArrayNotHasKey('key_hash', $listRes->json('data.0'));

        // Partial update (deactivate switch)
        $this->putJson("/api/api-clients/{$clientId}", ['is_active' => false])
            ->assertOk()
            ->assertJsonPath('client.is_active', false);

        // Rotate key
        $rotateRes = $this->postJson("/api/api-clients/{$clientId}/rotate")->assertOk();
        $rotatedKey = $rotateRes->json('plain_text_key');
        $this->assertNotSame($plainKey, $rotatedKey);

        // Old key must fail, new key (after reactivation) must succeed
        $this->putJson("/api/api-clients/{$clientId}", ['is_active' => true])->assertOk();
        $this->withHeader('X-API-Key', $plainKey)->getJson('/api/v1/products')->assertStatus(401);
        $this->withHeader('X-API-Key', $rotatedKey)->getJson('/api/v1/products')->assertOk();

        // Delete client revokes access immediately
        $this->deleteJson("/api/api-clients/{$clientId}")->assertOk();
        $this->withHeader('X-API-Key', $rotatedKey)->getJson('/api/v1/products')->assertStatus(401);
    }

    public function test_api_key_authentication_guards_status_expiry_ip_and_rate_limit(): void
    {
        $this->getJson('/api/v1/products')->assertStatus(401);
        $this->withHeader('X-API-Key', 'zcmc_api_invalid_key')->getJson('/api/v1/products')->assertStatus(401);

        $plainKey = ApiClient::generatePlainKey();
        $client = ApiClient::create([
            'name' => 'BizBox Bridge',
            'system_code' => 'BIZBOX',
            'key_prefix' => ApiClient::prefixFromKey($plainKey),
            'key_hash' => ApiClient::hashKey($plainKey),
            'is_active' => true,
            'rate_limit_per_minute' => 2,
            'allowed_ips' => ['127.0.0.1'],
            'expires_at' => now()->addDay(),
        ]);

        // Works via X-API-Key
        $this->withHeader('X-API-Key', $plainKey)
            ->getJson('/api/v1/products')
            ->assertOk()
            ->assertHeader('X-RateLimit-Limit', '2')
            ->assertHeader('X-RateLimit-Remaining', '1');

        // Works via Authorization: Bearer
        $this->withHeader('Authorization', "Bearer {$plainKey}")
            ->getJson('/api/v1/products')
            ->assertOk()
            ->assertHeader('X-RateLimit-Remaining', '0');

        // 3rd request within the minute hits rate limit
        $this->withHeader('X-API-Key', $plainKey)
            ->getJson('/api/v1/products')
            ->assertStatus(429)
            ->assertHeader('Retry-After');

        $client->refresh();
        $this->assertSame(2, $client->requests_count);
        $this->assertNotNull($client->last_used_at);

        // IP allowlist rejection
        $client->update(['allowed_ips' => ['10.20.30.40'], 'rate_limit_per_minute' => 120]);
        $this->withHeader('X-API-Key', $plainKey)->getJson('/api/v1/products')->assertStatus(403);

        // Expired key rejection
        $client->update(['allowed_ips' => null, 'expires_at' => now()->subMinute()]);
        $this->withHeader('X-API-Key', $plainKey)->getJson('/api/v1/products')->assertStatus(403);

        // Inactive client rejection
        $client->update(['expires_at' => null, 'is_active' => false]);
        $this->withHeader('X-API-Key', $plainKey)->getJson('/api/v1/products')->assertStatus(403);
    }

    public function test_v1_products_endpoints_filters_lookup_and_detail(): void
    {
        $plainKey = ApiClient::generatePlainKey();
        ApiClient::create([
            'name' => 'Warehouse App',
            'key_prefix' => ApiClient::prefixFromKey($plainKey),
            'key_hash' => ApiClient::hashKey($plainKey),
            'is_active' => true,
            'rate_limit_per_minute' => 120,
        ]);

        $headers = ['X-API-Key' => $plainKey];

        // Full list returns both products with standardized shape
        $listRes = $this->withHeaders($headers)->getJson('/api/v1/products');
        $listRes->assertOk()
            ->assertJsonPath('meta.total', 2);

        // Filter by internal_category_code
        $this->withHeaders($headers)
            ->getJson('/api/v1/products?internal_category_code=OF-SUP')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.erp_item_code', '14111507-OF-SUP-01');

        // Filter by parent category_key hierarchy (14000000 -> descendant 14111507)
        $this->withHeaders($headers)
            ->getJson('/api/v1/products?category_key=14000000')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.erp_item_code', '14111507-OF-SUP-01');

        // Filter by has_image=true / false
        $this->withHeaders($headers)
            ->getJson('/api/v1/products?has_image=true')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $this->productWithImage->id);

        $this->withHeaders($headers)
            ->getJson('/api/v1/products?has_image=false')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $this->productWithoutImage->id);

        // Filter by updated_since
        $this->withHeaders($headers)
            ->getJson('/api/v1/products?updated_since='.urlencode(now()->subHour()->toIso8601String()))
            ->assertOk()
            ->assertJsonPath('meta.total', 2);

        $this->withHeaders($headers)
            ->getJson('/api/v1/products?updated_since='.urlencode(now()->addHour()->toIso8601String()))
            ->assertOk()
            ->assertJsonPath('meta.total', 0);

        $this->withHeaders($headers)
            ->getJson('/api/v1/products?updated_since=not-a-date')
            ->assertStatus(422);

        // Exact lookup by each supported code
        $this->withHeaders($headers)->getJson('/api/v1/products/lookup')
            ->assertStatus(422);

        $this->withHeaders($headers)->getJson('/api/v1/products/lookup?erp_item_code=UNKNOWN')
            ->assertStatus(404);

        $this->withHeaders($headers)->getJson('/api/v1/products/lookup?stock_card_number=SC-1001')
            ->assertOk()
            ->assertJsonPath('data.id', $this->productWithImage->id)
            ->assertJsonPath('data.bizbox_item_code', 'BZ-OFC-001');

        $this->withHeaders($headers)->getJson('/api/v1/products/lookup?bizbox_item_code=BZ-MED-001')
            ->assertOk()
            ->assertJsonPath('data.id', $this->productWithoutImage->id);

        // Single product detail includes image_url, hierarchy, and price_history
        $detailRes = $this->withHeaders($headers)->getJson("/api/v1/products/{$this->productWithImage->id}");
        $detailRes->assertOk()
            ->assertJsonPath('data.id', $this->productWithImage->id)
            ->assertJsonPath('data.internal_category.code', 'OF-SUP')
            ->assertJsonCount(1, 'data.price_history');
        $this->assertStringContainsString('product_images/paper.jpg', (string) $detailRes->json('data.image_url'));

        // Price history endpoint
        $this->withHeaders($headers)
            ->getJson("/api/v1/products/{$this->productWithImage->id}/price-history")
            ->assertOk()
            ->assertJsonPath('product_id', $this->productWithImage->id)
            ->assertJsonCount(1, 'data');

        // Reference endpoints: internal categories, UNSPSC categories, item units
        $this->withHeaders($headers)->getJson('/api/v1/internal-categories')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->withHeaders($headers)->getJson('/api/v1/categories?search=gloves')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.key', 42132203);

        $this->withHeaders($headers)->getJson('/api/v1/categories/14111507')
            ->assertOk()
            ->assertJsonPath('category.key', 14111507)
            ->assertJsonCount(1, 'ancestors');

        $this->withHeaders($headers)->getJson('/api/v1/categories/99999999')
            ->assertStatus(404);

        $this->withHeaders($headers)->getJson('/api/v1/item-units')
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }
}
