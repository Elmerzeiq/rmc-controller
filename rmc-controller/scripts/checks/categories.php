<?php

use App\Models\AuditLog;
use App\Models\Category;
use App\Services\AuditLogService;
use App\Services\CategoryManagementService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Included by check-bom-master.php; uses only its private in-memory database.
$categoryEnvironment = $app->environment();
$app->instance('env', 'testing');
DB::beginTransaction();
try {
    auth()->guard('web')->setUser($user->fresh());
    $categoryCountBefore = Category::count();
    $check(Schema::getColumnListing('categories') === ['id', 'name', 'created_at', 'updated_at'],
        'Category master must store only its name plus technical columns.');
    $categoryCookies = [];
    $categoryHttp = function ($method, $url, $payload = []) use ($httpKernel, &$categoryCookies) {
        $response = $httpKernel->handle(Request::create(
            $url, $method, $payload, $categoryCookies, [], ['HTTP_ACCEPT' => 'application/json'],
        ));
        foreach ($response->headers->getCookies() as $cookie) {
            $categoryCookies[$cookie->getName()] = $cookie->getValue();
        }

        return $response;
    };
    $categoryList = $categoryHttp('GET', route('categories.index'));
    $check($categoryList->getStatusCode() === 200 && str_contains($categoryList->getContent(), 'Master Kategori'),
        'The empty category master must render for Admin.');
    $categoryDom = new DOMDocument;
    @$categoryDom->loadHTML($categoryList->getContent());
    $categoryXpath = new DOMXPath($categoryDom);
    $check($categoryXpath->query('//a[contains(@class,"nav-link") and @aria-current="page" and normalize-space(.)="Kategori"]')->length === 1,
        'Master Kategori must have exactly one active sidebar item.');
    $categoryForm = $categoryHttp('GET', route('categories.create'));
    @$categoryDom->loadHTML($categoryForm->getContent());
    $categoryXpath = new DOMXPath($categoryDom);
    $check($categoryForm->getStatusCode() === 200 &&
        $categoryXpath->query('//form[@action="'.route('categories.store').'"]//input[not(@type="hidden")]')->length === 1 &&
        $categoryXpath->query('//input[@name="name" and @data-uppercase and @required]')->length === 1 &&
        $categoryXpath->query('//input[@name="code"] | //select[@name="is_active"]')->length === 0,
        'Category form must expose only the name field with automatic uppercase input.');

    auth()->guard('web')->setUser($staff);
    $check($categoryHttp('POST', route('categories.store'), ['name' => '  test bolt  '])->getStatusCode() === 302,
        'Staff must be able to add a category using only its name.');
    $testCategory = Category::where('name', 'TEST BOLT')->firstOrFail();
    $check($categoryHttp('POST', route('categories.store'), ['name' => 'test bolt'])->getStatusCode() === 422 && Category::count() === $categoryCountBefore + 1,
        'Duplicate category names must be rejected after trimming and uppercase normalization.');
    foreach (['', '   ', null, [], str_repeat('A', 101)] as $invalidName) {
        $check($categoryHttp('POST', route('categories.store'), ['name' => $invalidName])->getStatusCode() === 422 && Category::count() === $categoryCountBefore + 1,
            'Category name must be a nonempty string of at most one hundred characters.');
    }
    $check($categoryHttp('GET', route('categories.edit', $testCategory))->getStatusCode() === 200,
        'Staff must be able to open the category edit form.');
    $check($categoryHttp('PUT', route('categories.update', $testCategory), ['name' => 'test bolt'])->getStatusCode() === 302,
        'Keeping the same category name must pass the update uniqueness rule.');
    $check($categoryHttp('PUT', route('categories.update', $testCategory), ['name' => ' check bracket '])->getStatusCode() === 302 &&
        $testCategory->fresh()->name === 'CHECK BRACKET', 'Editing must persist a trimmed uppercase category name.');
    $check($categoryHttp('POST', route('categories.store'), ['name' => 'Other category'])->getStatusCode() === 302,
        'Another category must be creatable without a code or status.');
    $check($categoryHttp('PUT', route('categories.update', $testCategory), ['name' => 'other category'])->getStatusCode() === 422 &&
        $testCategory->fresh()->name === 'CHECK BRACKET', 'Renaming to another category must reject duplicate names.');
    $searchCategoryPage = $categoryHttp('GET', route('categories.index'), ['q' => 'bracket']);
    $check($searchCategoryPage->getStatusCode() === 200 && str_contains($searchCategoryPage->getContent(), 'CHECK BRACKET') &&
        ! str_contains($searchCategoryPage->getContent(), 'OTHER CATEGORY'), 'Category search must match names.');
    $check($categoryHttp('DELETE', route('categories.destroy', $testCategory), ['confirmed' => 1])->getStatusCode() === 403,
        'Staff cannot delete categories.');

    auth()->guard('web')->setUser($viewer);
    $check($categoryHttp('GET', route('categories.index'))->getStatusCode() === 200 &&
        $categoryHttp('GET', route('categories.create'))->getStatusCode() === 403 &&
        $categoryHttp('POST', route('categories.store'), ['name' => 'Denied'])->getStatusCode() === 403 &&
        $categoryHttp('PUT', route('categories.update', $testCategory), ['name' => 'Denied'])->getStatusCode() === 403 &&
        $categoryHttp('DELETE', route('categories.destroy', $testCategory), ['confirmed' => 1])->getStatusCode() === 403,
        'Viewer can read categories but cannot create, update or delete them.');
    foreach ([$denied, $inactive] as $categoryDeniedUser) {
        auth()->guard('web')->setUser($categoryDeniedUser);
        $check($categoryHttp('GET', route('categories.index'))->getStatusCode() === 403,
            'Unauthorized and inactive users must not access category management.');
    }
    auth()->guard('web')->forgetUser();
    $check($categoryHttp('GET', route('categories.index'))->getStatusCode() === 401, 'Guests cannot access category management.');
    auth()->guard('web')->setUser($user->fresh());
    $categoryAdminPage = $categoryHttp('GET', route('categories.index'));
    @$categoryDom->loadHTML($categoryAdminPage->getContent());
    $categoryXpath = new DOMXPath($categoryDom);
    $check($categoryXpath->query('//form[input[@name="_method" and @value="DELETE"]]')->length === $categoryCountBefore + 2 &&
        $categoryXpath->query('//button[@disabled and contains(@aria-label,"Hapus kategori")]')->length === 0,
        'Admin must have an enabled delete button for each standalone category.');
    $check($categoryHttp('DELETE', route('categories.destroy', $testCategory))->getStatusCode() === 422 &&
        Category::whereKey($testCategory->id)->exists(), 'Deleting a category requires confirmation.');
    $check($categoryHttp('DELETE', route('categories.destroy', $testCategory), ['confirmed' => 1])->getStatusCode() === 302 &&
        ! DB::table('categories')->where('id', $testCategory->id)->exists(), 'Admin deletion must permanently remove the category row.');
    $check(AuditLog::where('action', 'category.create')->exists() && AuditLog::where('action', 'category.update')->exists() &&
        AuditLog::where('action', 'category.delete')->exists(), 'Category changes must be audited.');

    $originalCategoryAudit = app(AuditLogService::class);
    $app->instance(AuditLogService::class, new class extends AuditLogService
    {
        public function record(string $action, object|string $entity, ?array $before = null, ?array $after = null): AuditLog
        {
            throw new RuntimeException('Synthetic category audit failure.');
        }
    });
    try {
        $categoryFailureObserved = false;
        try {
            app(CategoryManagementService::class)->save(['name' => 'should roll back']);
        } catch (RuntimeException $error) {
            $categoryFailureObserved = $error->getMessage() === 'Synthetic category audit failure.';
        }
        $check($categoryFailureObserved && ! Category::where('name', 'SHOULD ROLL BACK')->exists(),
            'Failed audit must roll back the new category.');
    } finally {
        $app->instance(AuditLogService::class, $originalCategoryAudit);
    }

    // Reproduce the discarded implementation's remaining table without touching BOM.
    $legacyCategorySnapshot = DB::table('categories')->orderBy('id')->get()->toJson();
    $legacyBomSnapshot = DB::table('bom_master')->orderBy('id')->get()->toJson();
    Schema::table('categories', function (Blueprint $table) {
        $table->dropUnique(['name']);
        $table->string('code')->nullable()->unique();
        $table->boolean('is_active')->default(true);
    });
    $categoryMigration = require dirname(__DIR__, 2).'/database/migrations/2026_11_05_000004_create_category_name_master.php';
    $categoryMigration->up();
    $check(Schema::getColumnListing('categories') === ['id', 'name', 'created_at', 'updated_at'] &&
        Schema::hasIndex('categories', ['name'], 'unique') &&
        DB::table('categories')->orderBy('id')->get()->toJson() === $legacyCategorySnapshot &&
        DB::table('bom_master')->orderBy('id')->get()->toJson() === $legacyBomSnapshot,
        'Upgrading the legacy table must retain category names and BOM data while removing extra category columns.');
} finally {
    DB::rollBack();
    $app->instance('env', $categoryEnvironment);
    auth()->guard('web')->setUser($user->fresh());
}
