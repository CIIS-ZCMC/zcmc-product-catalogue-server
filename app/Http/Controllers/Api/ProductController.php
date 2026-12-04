<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreProductRequest;
use App\Http\Requests\UpdateProductRequest;
use App\Models\ActivityLog;
use App\Models\Category;
use App\Models\InternalCategory;
use App\Models\Product;
use App\Models\SystemSetting;
use App\Services\ProductExportImportService;
use App\Services\ProductService;
use App\Services\UniformNamingService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Controller handling Product Catalogue operations.
 * Following SRP: Coordinates HTTP layer.
 * Following DIP: Injects ProductService, UniformNamingService, and ProductExportImportService.
 */
class ProductController extends Controller
{
    public function __construct(
        protected ProductService $productService,
        protected UniformNamingService $namingService,
        protected ProductExportImportService $exportImportService
    ) {}

    /**
     * List products with pagination, search, and category tree filters.
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = (int) $request->input('per_page', 15);
        $perPage = max(5, min(100, $perPage));

        $products = $this->productService->listProducts($request->all(), $perPage);

        return response()->json($products);
    }

    /**
     * Retrieve single product with full category path.
     */
    public function show(int $id): JsonResponse
    {
        $product = Product::with(['categoryRelation', 'internalCategory', 'priceHistories'])->findOrFail($id);

        return response()->json([
            'product' => $product,
            'category_path' => $product->full_category_path,
            'category_hierarchy' => $product->category_hierarchy,
            'price_history' => $product->priceHistories,
        ]);
    }

    /**
     * Preview next sequential ERP item code based on category code and internal category code.
     */
    public function nextErpCode(Request $request): JsonResponse
    {
        $categoryCode = $request->query('category_code');
        $categoryKey = $request->query('category_key');
        $internalCatCode = $request->query('internal_category_code');
        $internalCatId = $request->query('internal_category_id');

        // Resolve category code from category_key if not provided directly
        if (empty($categoryCode) && ! empty($categoryKey)) {
            $cat = Category::find($categoryKey);
            if ($cat) {
                $categoryCode = $cat->code;
            }
        }

        if (! $internalCatCode && $internalCatId) {
            $cat = InternalCategory::find($internalCatId);
            if ($cat) {
                $internalCatCode = $cat->code;
            }
        }

        if (empty($categoryCode) || empty($internalCatCode)) {
            return response()->json([
                'erp_item_code' => '',
                'message' => 'Both category code and internal category code are required to generate ERP code.',
            ]);
        }

        $code = $this->productService->generateNextErpCode($categoryCode, $internalCatCode);

        return response()->json([
            'erp_item_code' => $code,
        ]);
    }

    /**
     * Create a new catalogue product.
     */
    public function store(StoreProductRequest $request): JsonResponse
    {
        $data = $request->validated();

        if ($denied = $this->denyCategories($request, [(int) $data['internal_category_id']])) {
            return $denied;
        }

        $product = $this->productService->createProduct($data);

        return response()->json([
            'message' => 'Product catalogue item created successfully.',
            'product' => $product,
        ], 201);
    }

    /**
     * Update an existing product.
     */
    public function update(UpdateProductRequest $request, int $id): JsonResponse
    {
        $user = $request->user();
        $product = Product::findOrFail($id);
        $data = $request->validated();

        // Both the current and the target internal category must be assigned to an encoder.
        $oldCategory = $product->internal_category_id;
        $newCategory = $data['internal_category_id'] ?? $oldCategory;
        if ($denied = $this->denyCategories($request, [$oldCategory, $newCategory])) {
            return $denied;
        }

        // Password confirmation requirement on edit is toggleable by administrators
        $requirePassword = SystemSetting::getBool('require_password_on_edit', false);

        if ($requirePassword && (! $user || ! $user->is_admin)) {
            $password = $request->input('confirm_password') ?? $request->input('password');
            if (empty($password)) {
                return response()->json([
                    'message' => 'Password confirmation is required to update an existing catalogue item.',
                    'errors' => [
                        'confirm_password' => ['Password confirmation is required for end users.'],
                    ],
                ], 422);
            }

            if (! Hash::check($password, $user->password)) {
                return response()->json([
                    'message' => 'Invalid password confirmation. Please enter your correct account password.',
                    'errors' => [
                        'confirm_password' => ['The password you entered is incorrect.'],
                    ],
                ], 422);
            }
        }

        unset($data['confirm_password'], $data['password']);

        $updated = $this->productService->updateProduct($product, $data);

        return response()->json([
            'message' => 'Product updated successfully.',
            'product' => $updated,
        ]);
    }

    /**
     * Delete a product (Administrator only).
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $user->is_admin) {
            return response()->json([
                'message' => 'Unauthorized action. Only administrators can delete catalogue products.',
            ], 403);
        }

        $product = Product::findOrFail($id);
        $this->productService->deleteProduct($product);

        return response()->json([
            'message' => 'Product removed from catalogue.',
        ]);
    }

    /**
     * Return a 403 response unless the user may write to every given internal category.
     *
     * @param  array<int, int|null>  $categoryIds
     */
    private function denyCategories(Request $request, array $categoryIds): ?JsonResponse
    {
        $user = $request->user();

        foreach (array_unique($categoryIds, SORT_REGULAR) as $categoryId) {
            if (! $user->canWriteInternalCategory($categoryId === null ? null : (int) $categoryId)) {
                return response()->json([
                    'message' => 'You are not assigned to this internal category.',
                ], 403);
            }
        }

        return null;
    }

    /**
     * Uniform Naming Validator and Assistant for Procurement Unit.
     */
    public function validateNaming(Request $request): JsonResponse
    {
        $description = (string) $request->input('description', '');
        $result = $this->namingService->validate($description);

        return response()->json($result);
    }

    /**
     * Export products to CSV matching the client's template.
     */
    public function export(Request $request): StreamedResponse
    {
        return $this->exportImportService->exportCsv($request->all());
    }

    /**
     * Import products from CSV file.
     */
    public function import(Request $request): JsonResponse
    {
        $request->validate([
            'file' => 'required|file|mimes:csv,txt|max:10240',
        ]);

        try {
            $result = $this->exportImportService->importCsv($request->file('file'), $request->user());
        } catch (AuthorizationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }

        ActivityLog::record(
            'IMPORTED',
            "CSV bulk import: {$result['imported']} products added, {$result['updated']} products updated",
            'Product',
            null,
            'Bulk CSV Import',
            null,
            ['imported_count' => $result['imported'], 'updated_count' => $result['updated'], 'filename' => $request->file('file')->getClientOriginalName()]
        );

        return response()->json([
            'message' => "Import complete. {$result['imported']} added, {$result['updated']} updated.",
            'imported' => $result['imported'],
            'updated' => $result['updated'],
            'errors' => $result['errors'],
        ]);
    }

    /**
     * Upload Technical Specifications PDF file for a product.
     */
    public function uploadSpecsPdf(Request $request): JsonResponse
    {
        $request->validate([
            'file' => 'required|file|mimes:pdf|max:20480',
        ]);

        return $this->handleFileUpload(
            $request,
            'tech_specs',
            'PDF_UPLOADED',
            'Uploaded technical specification PDF',
            'Technical specifications PDF uploaded successfully.'
        );
    }

    /**
     * Upload a product photograph (JPG, PNG, WebP, or GIF, up to 10 MB).
     */
    public function uploadImage(Request $request): JsonResponse
    {
        $request->validate([
            'file' => 'required|image|mimes:jpeg,jpg,png,webp,gif|max:10240',
        ]);

        return $this->handleFileUpload(
            $request,
            'product_images',
            'IMAGE_UPLOADED',
            'Uploaded product photo',
            'Product photo uploaded successfully.'
        );
    }

    /**
     * Serve an uploaded product file (image or technical specification PDF) from the configured disk.
     */
    public function serveFile(string $path): StreamedResponse
    {
        $normalized = ltrim($path, '/');

        if (
            str_contains($normalized, '..')
            || str_contains($normalized, "\0")
            || (! str_starts_with($normalized, 'tech_specs/') && ! str_starts_with($normalized, 'product_images/'))
        ) {
            abort(404);
        }

        $disk = config('filesystems.default', 's3');

        if (! Storage::disk($disk)->exists($normalized)) {
            abort(404);
        }

        return Storage::disk($disk)->response($normalized, basename($normalized), [
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }

    /**
     * Store a validated upload on the configured disk, log it, and return the public API URL.
     */
    private function handleFileUpload(
        Request $request,
        string $directory,
        string $activityAction,
        string $activityPrefix,
        string $successMessage
    ): JsonResponse {
        $file = $request->file('file');
        $originalName = $file->getClientOriginalName();
        $disk = config('filesystems.default', 's3');
        $path = $file->store($directory, $disk);

        if (! is_string($path) || $path === '') {
            return response()->json([
                'message' => 'Failed to store uploaded file on the configured storage disk.',
            ], 500);
        }

        ActivityLog::record(
            $activityAction,
            "{$activityPrefix}: {$originalName}",
            'Product',
            null,
            $originalName,
            null,
            ['original_filename' => $originalName, 'file_path' => $path]
        );

        return response()->json([
            'message' => $successMessage,
            'file_path' => $path,
            'file_url' => Product::resolveStorageUrl($path),
            'original_filename' => $originalName,
        ]);
    }

    /**
     * Retrieve unit price change history for a product.
     */
    public function priceHistory(int $id): JsonResponse
    {
        $product = Product::findOrFail($id);

        return response()->json([
            'product_id' => $product->id,
            'current_price' => (float) $product->unit_price,
            'history' => $product->priceHistories,
        ]);
    }
}
