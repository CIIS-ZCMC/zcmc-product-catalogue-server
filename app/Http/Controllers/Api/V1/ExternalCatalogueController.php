<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\ExternalProductResource;
use App\Models\Category;
use App\Models\InternalCategory;
use App\Models\ItemUnit;
use App\Models\Product;
use App\Services\CategoryService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Read-only REST API v1 endpoints for integrating external ZCMC systems
 * (PPMP, BizBox, Stock Card, Inventory, and Procurement portals).
 */
class ExternalCatalogueController extends Controller
{
    public function __construct(
        protected CategoryService $categoryService
    ) {}

    /**
     * Public health check & API metadata.
     */
    public function health(): JsonResponse
    {
        return response()->json([
            'status' => 'ok',
            'service' => config('app.name', 'ZCMC Product Catalogue API'),
            'api_version' => 'v1',
            'timestamp' => now()->toIso8601String(),
        ]);
    }

    /**
     * Public OpenAPI 3.0.3 JSON specification for external developers.
     */
    public function openapi(Request $request): JsonResponse
    {
        $baseUrl = rtrim($request->getSchemeAndHttpHost(), '/').'/api/v1';

        return response()->json([
            'openapi' => '3.0.3',
            'info' => [
                'title' => 'ZCMC Product Catalogue External REST API',
                'version' => '1.0.0',
                'description' => 'Read-only REST API for integrating Zamboanga City Medical Center standardized product catalogue, images, pricing history, UNSPSC hierarchy, and internal categories into external systems.',
            ],
            'servers' => [
                ['url' => $baseUrl, 'description' => 'Active server'],
            ],
            'components' => [
                'securitySchemes' => [
                    'ApiKeyAuth' => [
                        'type' => 'apiKey',
                        'in' => 'header',
                        'name' => 'X-API-Key',
                        'description' => 'API key issued in Admin > API & integrations',
                    ],
                    'BearerAuth' => [
                        'type' => 'http',
                        'scheme' => 'bearer',
                        'description' => 'Alternative header: Authorization: Bearer <api_key>',
                    ],
                ],
                'schemas' => [
                    'Product' => [
                        'type' => 'object',
                        'properties' => [
                            'id' => ['type' => 'integer'],
                            'erp_item_code' => ['type' => 'string', 'nullable' => true],
                            'bizbox_item_code' => ['type' => 'string', 'nullable' => true],
                            'philgeps_code' => ['type' => 'string', 'nullable' => true],
                            'stock_card_number' => ['type' => 'string', 'nullable' => true],
                            'unspsc_code' => ['type' => 'string', 'nullable' => true],
                            'noun' => ['type' => 'string', 'nullable' => true],
                            'type' => ['type' => 'string', 'nullable' => true],
                            'material_composition' => ['type' => 'string', 'nullable' => true],
                            'key_attributes' => ['type' => 'string', 'nullable' => true],
                            'size' => ['type' => 'string', 'nullable' => true],
                            'item_description' => ['type' => 'string'],
                            'uom' => ['type' => 'string'],
                            'unit_price' => ['type' => 'number', 'format' => 'float'],
                            'other_specs' => ['type' => 'string', 'nullable' => true],
                            'image_url' => ['type' => 'string', 'nullable' => true],
                            'tech_specs_pdf_url' => ['type' => 'string', 'nullable' => true],
                            'internal_category_id' => ['type' => 'integer', 'nullable' => true],
                            'internal_category_code' => ['type' => 'string', 'nullable' => true],
                            'category_key' => ['type' => 'integer', 'nullable' => true],
                            'full_category_path' => ['type' => 'string', 'nullable' => true],
                            'created_at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
                            'updated_at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
                        ],
                    ],
                ],
            ],
            'paths' => [
                '/health' => [
                    'get' => [
                        'summary' => 'Service health check',
                        'responses' => ['200' => ['description' => 'Service healthy']],
                    ],
                ],
                '/openapi.json' => [
                    'get' => [
                        'summary' => 'OpenAPI 3.0.3 JSON specification',
                        'responses' => ['200' => ['description' => 'OpenAPI JSON document']],
                    ],
                ],
                '/products' => [
                    'get' => [
                        'summary' => 'List and filter catalogue products',
                        'security' => [['ApiKeyAuth' => []], ['BearerAuth' => []]],
                        'parameters' => [
                            ['name' => 'search', 'in' => 'query', 'schema' => ['type' => 'string']],
                            ['name' => 'internal_category_code', 'in' => 'query', 'schema' => ['type' => 'string']],
                            ['name' => 'internal_category_id', 'in' => 'query', 'schema' => ['type' => 'integer']],
                            ['name' => 'category_key', 'in' => 'query', 'schema' => ['type' => 'integer']],
                            ['name' => 'unspsc_code', 'in' => 'query', 'schema' => ['type' => 'string']],
                            ['name' => 'uom', 'in' => 'query', 'schema' => ['type' => 'string']],
                            ['name' => 'has_image', 'in' => 'query', 'schema' => ['type' => 'boolean']],
                            ['name' => 'updated_since', 'in' => 'query', 'schema' => ['type' => 'string', 'format' => 'date-time']],
                            ['name' => 'sort_by', 'in' => 'query', 'schema' => ['type' => 'string', 'enum' => ['id', 'erp_item_code', 'item_description', 'unit_price', 'uom', 'created_at', 'updated_at']]],
                            ['name' => 'sort_order', 'in' => 'query', 'schema' => ['type' => 'string', 'enum' => ['asc', 'desc']]],
                            ['name' => 'per_page', 'in' => 'query', 'schema' => ['type' => 'integer', 'default' => 25, 'minimum' => 1, 'maximum' => 200]],
                            ['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer', 'default' => 1]],
                        ],
                        'responses' => [
                            '200' => ['description' => 'Paginated list of catalogue products'],
                            '401' => ['description' => 'Missing or invalid API key'],
                            '429' => ['description' => 'Rate limit exceeded'],
                        ],
                    ],
                ],
                '/products/lookup' => [
                    'get' => [
                        'summary' => 'Exact lookup by ERP, BizBox, PhilGEPS, or Stock Card code',
                        'security' => [['ApiKeyAuth' => []], ['BearerAuth' => []]],
                        'parameters' => [
                            ['name' => 'erp_item_code', 'in' => 'query', 'schema' => ['type' => 'string']],
                            ['name' => 'bizbox_item_code', 'in' => 'query', 'schema' => ['type' => 'string']],
                            ['name' => 'philgeps_code', 'in' => 'query', 'schema' => ['type' => 'string']],
                            ['name' => 'stock_card_number', 'in' => 'query', 'schema' => ['type' => 'string']],
                        ],
                        'responses' => [
                            '200' => ['description' => 'Matched product record'],
                            '404' => ['description' => 'Product not found'],
                            '422' => ['description' => 'No lookup code provided'],
                        ],
                    ],
                ],
                '/products/{id}' => [
                    'get' => [
                        'summary' => 'Retrieve a single product with image, specs PDF, hierarchy, and price history',
                        'security' => [['ApiKeyAuth' => []], ['BearerAuth' => []]],
                        'parameters' => [
                            ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
                        ],
                        'responses' => [
                            '200' => ['description' => 'Product details'],
                            '404' => ['description' => 'Product not found'],
                        ],
                    ],
                ],
                '/products/{id}/price-history' => [
                    'get' => [
                        'summary' => 'Historical unit price changes for a product',
                        'security' => [['ApiKeyAuth' => []], ['BearerAuth' => []]],
                        'parameters' => [
                            ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
                        ],
                        'responses' => [
                            '200' => ['description' => 'Price history entries'],
                            '404' => ['description' => 'Product not found'],
                        ],
                    ],
                ],
                '/internal-categories' => [
                    'get' => [
                        'summary' => 'List all ZCMC internal categories with product counts',
                        'security' => [['ApiKeyAuth' => []], ['BearerAuth' => []]],
                        'responses' => ['200' => ['description' => 'List of internal categories']],
                    ],
                ],
                '/categories' => [
                    'get' => [
                        'summary' => 'Search and paginate UNSPSC categories',
                        'security' => [['ApiKeyAuth' => []], ['BearerAuth' => []]],
                        'parameters' => [
                            ['name' => 'search', 'in' => 'query', 'schema' => ['type' => 'string']],
                            ['name' => 'level', 'in' => 'query', 'schema' => ['type' => 'integer']],
                            ['name' => 'parent_key', 'in' => 'query', 'schema' => ['type' => 'integer']],
                            ['name' => 'per_page', 'in' => 'query', 'schema' => ['type' => 'integer', 'default' => 25]],
                        ],
                        'responses' => ['200' => ['description' => 'Paginated UNSPSC categories']],
                    ],
                ],
                '/categories/{key}' => [
                    'get' => [
                        'summary' => 'Retrieve a UNSPSC category node with ancestors and child categories',
                        'security' => [['ApiKeyAuth' => []], ['BearerAuth' => []]],
                        'parameters' => [
                            ['name' => 'key', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
                        ],
                        'responses' => [
                            '200' => ['description' => 'Category node details'],
                            '404' => ['description' => 'Category not found'],
                        ],
                    ],
                ],
                '/item-units' => [
                    'get' => [
                        'summary' => 'List standardized ERP Units of Measure (UOM)',
                        'security' => [['ApiKeyAuth' => []], ['BearerAuth' => []]],
                        'responses' => ['200' => ['description' => 'List of standardized UOMs']],
                    ],
                ],
            ],
        ]);
    }

    /**
     * Paginated products list with search and sync-friendly filters.
     */
    public function products(Request $request): JsonResponse
    {
        $perPage = max(1, min(200, (int) $request->input('per_page', 25)));
        $query = Product::with(['categoryRelation', 'internalCategory']);

        if ($request->filled('search')) {
            $query->search((string) $request->input('search'));
        }

        if ($request->filled('internal_category_id')) {
            $query->where('internal_category_id', (int) $request->input('internal_category_id'));
        }

        if ($request->filled('internal_category_code')) {
            $code = strtolower(trim((string) $request->input('internal_category_code')));
            $query->whereHas('internalCategory', fn ($q) => $q->whereRaw('LOWER(code) = ?', [$code]));
        }

        if ($request->filled('category_key')) {
            $query->filterByCategory($request->input('category_key'));
        }

        if ($request->filled('unspsc_code')) {
            $query->where('unspsc_code', trim((string) $request->input('unspsc_code')));
        }

        if ($request->filled('uom') && strtolower((string) $request->input('uom')) !== 'all') {
            $query->whereRaw('LOWER(uom) = ?', [strtolower(trim((string) $request->input('uom')))]);
        }

        if ($request->has('has_image') && $request->input('has_image') !== '' && $request->input('has_image') !== null) {
            $hasImage = filter_var($request->input('has_image'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($hasImage === true) {
                $query->whereNotNull('image_path')->where('image_path', '!=', '');
            } elseif ($hasImage === false) {
                $query->where(fn ($q) => $q->whereNull('image_path')->orWhere('image_path', ''));
            }
        }

        if ($request->filled('updated_since')) {
            try {
                $since = Carbon::parse((string) $request->input('updated_since'))
                    ->setTimezone(config('app.timezone', 'UTC'));
                $query->where('updated_at', '>=', $since);
            } catch (\Throwable $e) {
                return response()->json([
                    'message' => 'Invalid updated_since timestamp. Use ISO-8601 format (e.g. 2026-12-01T00:00:00Z).',
                ], 422);
            }
        }

        $allowedSorts = ['id', 'erp_item_code', 'item_description', 'unit_price', 'uom', 'created_at', 'updated_at'];
        $sortBy = (string) $request->input('sort_by', 'id');
        $sortOrder = strtolower((string) $request->input('sort_order', 'asc')) === 'desc' ? 'desc' : 'asc';
        $query->orderBy(in_array($sortBy, $allowedSorts, true) ? $sortBy : 'id', $sortOrder);

        $paginator = $query->paginate($perPage);

        return ExternalProductResource::collection($paginator)->response();
    }

    /**
     * Exact product lookup by ERP, BizBox, PhilGEPS, or Stock Card number.
     */
    public function lookupProduct(Request $request): JsonResponse
    {
        $fields = ['erp_item_code', 'bizbox_item_code', 'philgeps_code', 'stock_card_number'];
        $filters = [];

        foreach ($fields as $field) {
            $val = trim((string) $request->query($field, ''));
            if ($val !== '') {
                $filters[$field] = $val;
            }
        }

        if (empty($filters)) {
            return response()->json([
                'message' => 'Provide at least one lookup parameter: erp_item_code, bizbox_item_code, philgeps_code, or stock_card_number.',
            ], 422);
        }

        $query = Product::with(['categoryRelation', 'internalCategory', 'priceHistories']);
        foreach ($filters as $column => $value) {
            $query->where($column, $value);
        }

        $product = $query->first();
        if (! $product) {
            return response()->json([
                'message' => 'No catalogue product matches the given code.',
            ], 404);
        }

        return response()->json([
            'data' => (new ExternalProductResource($product))->resolve($request),
        ]);
    }

    /**
     * Retrieve a single product with image, datasheet, hierarchy, and price history.
     */
    public function showProduct(Request $request, int $id): JsonResponse
    {
        $product = Product::with(['categoryRelation', 'internalCategory', 'priceHistories'])->find($id);
        if (! $product) {
            return response()->json([
                'message' => 'Product not found.',
            ], 404);
        }

        return response()->json([
            'data' => (new ExternalProductResource($product))->resolve($request),
        ]);
    }

    /**
     * Retrieve historical unit price changes for a product.
     */
    public function priceHistory(int $id): JsonResponse
    {
        $product = Product::with('priceHistories')->find($id);
        if (! $product) {
            return response()->json([
                'message' => 'Product not found.',
            ], 404);
        }

        return response()->json([
            'product_id' => $product->id,
            'erp_item_code' => $product->erp_item_code,
            'item_description' => $product->item_description,
            'current_price' => (float) $product->unit_price,
            'data' => $product->priceHistories->map(fn ($h) => [
                'id' => $h->id,
                'old_price' => $h->old_price !== null ? (float) $h->old_price : null,
                'new_price' => (float) $h->new_price,
                'price_change' => (float) $h->price_change,
                'percentage_change' => (float) $h->percentage_change,
                'reason' => $h->reason,
                'changed_by' => $h->changed_by,
                'effective_date' => $h->effective_date?->toIso8601String(),
            ])->values()->all(),
        ]);
    }

    /**
     * List all ZCMC internal institutional categories with product counts.
     */
    public function internalCategories(): JsonResponse
    {
        $categories = InternalCategory::withCount('products')
            ->orderBy('name', 'asc')
            ->get();

        return response()->json([
            'data' => $categories,
        ]);
    }

    /**
     * Search and paginate UNSPSC categories.
     */
    public function categories(Request $request): JsonResponse
    {
        $perPage = max(1, min(200, (int) $request->input('per_page', 25)));
        $filters = $request->all();

        if (empty($filters['search']) && $request->filled('q')) {
            $filters['search'] = (string) $request->input('q');
        }

        return response()->json($this->categoryService->listCategories($filters, $perPage));
    }

    /**
     * Retrieve a UNSPSC category node along with ancestors and immediate children.
     */
    public function showCategory(int $key): JsonResponse
    {
        $exists = Category::where('key', $key)->exists();
        if (! $exists) {
            return response()->json([
                'message' => 'Category not found.',
            ], 404);
        }

        return response()->json($this->categoryService->getCategoryDetails($key));
    }

    /**
     * List standardized ERP Units of Measure (UOM).
     */
    public function itemUnits(): JsonResponse
    {
        $units = ItemUnit::orderBy('name', 'asc')->get();

        return response()->json([
            'data' => $units,
        ]);
    }
}
