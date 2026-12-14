<?php

use App\Models\AuditLog;
use App\Models\BomMaster;
use App\Models\Category;
use App\Services\AuditLogService;
use App\Services\CategoryManagementService;
use App\Services\ExcelHeaderMapper;
use App\Services\ImportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// Uses only the parent check script's private SQLite database and fixtures.
$comboEnvironment = $app->environment();
$app->instance('env', 'testing');
DB::beginTransaction();
try {
    auth()->guard('web')->setUser($user->fresh());
    app(CategoryManagementService::class)->save(['name' => 'check choose']);
    $comboCookies = [];
    $comboHttp = function ($method, $url, $payload = []) use ($httpKernel, &$comboCookies) {
        $response = $httpKernel->handle(Request::create(
            $url, $method, $payload, $comboCookies, [], ['HTTP_ACCEPT' => 'application/json'],
        ));
        foreach ($response->headers->getCookies() as $cookie) {
            $comboCookies[$cookie->getName()] = $cookie->getValue();
        }

        return $response;
    };
    $comboXpath = function ($response) {
        $dom = new DOMDocument;
        @$dom->loadHTML($response->getContent());

        return new DOMXPath($dom);
    };
    $comboToken = function ($response) use ($comboXpath) {
        return $comboXpath($response)->query('//input[@name="token"]')->item(0)?->getAttribute('value');
    };
    $comboFields = completeBomFixture([
        'part_no_fg_erp' => 'SYNTH-CATEGORY-COMBO-FG', 'part_no_erp' => 'SYNTH-CATEGORY-COMBO-MAT',
        'source' => 'LOCAL', 'supplier_raw' => 'SYNTH-CATEGORY-COMBO-SUPPLIER', 'use' => '1', 'category' => ' typed new ',
    ]);
    $comboCreate = $comboHttp('GET', route('bom.create'));
    $comboDom = $comboXpath($comboCreate);
    $check($comboCreate->getStatusCode() === 200 &&
        $comboDom->query('//input[@name="category" and @data-uppercase and @maxlength="100"]')->length === 1 &&
        $comboDom->query('//*[@data-category-combobox]/button[@type="button" and @data-bs-toggle="dropdown"]')->length === 1 &&
        $comboDom->query('//button[@data-category-option="CHECK CHOOSE"]')->length === 1,
        'BOM create must offer a typed category field and a visible dropdown populated from category names.');

    $comboCount = Category::count();
    $comboPreview = $comboHttp('POST', route('bom.preview'), $comboFields);
    $check($comboPreview->getStatusCode() === 200 && str_contains($comboPreview->getContent(), 'TYPED NEW') && Category::count() === $comboCount,
        'BOM preview must uppercase a typed category without registering it yet.');
    $comboSaved = $comboHttp('POST', route('bom.commit'), ['token' => $comboToken($comboPreview), 'confirmed' => 1]);
    $comboBom = BomMaster::currentMaster()->where('part_no_erp', $comboFields['part_no_erp'])->firstOrFail();
    $check($comboSaved->getStatusCode() === 302 && $comboBom->category === 'TYPED NEW' &&
        Category::where('name', 'TYPED NEW')->count() === 1 && Category::count() === $comboCount + 1,
        'Saving a typed category through HTTP must register one uppercase name in the master.');
    $comboEdit = $comboHttp('GET', route('bom.edit', $comboBom));
    $comboDom = $comboXpath($comboEdit);
    $check($comboEdit->getStatusCode() === 200 &&
        $comboDom->query('//input[@name="category" and @value="TYPED NEW"]')->length === 1 &&
        $comboDom->query('//button[@data-category-option="CHECK CHOOSE"]')->length === 1,
        'BOM edit must keep the current category and provide the same dropdown choices.');
    $comboExistingPreview = $comboHttp('POST', route('bom.preview'), [...$comboFields, 'bom_id' => $comboBom->id, 'category' => 'check choose']);
    $comboExistingSaved = $comboHttp('POST', route('bom.commit'), ['token' => $comboToken($comboExistingPreview), 'confirmed' => 1]);
    $check($comboExistingSaved->getStatusCode() === 302 && Category::count() === $comboCount + 1 &&
        BomMaster::currentMaster()->where('part_no_erp', $comboFields['part_no_erp'])->firstOrFail()->category === 'CHECK CHOOSE' &&
        $comboBom->fresh()->category === 'CHECK CHOOSE' &&
        BomMaster::currentMaster()->where('part_no_erp', $comboFields['part_no_erp'])->count() === 1,
        'Choosing an existing category must reuse the master and update the BOM row in place.');

    $invalidCombo = $comboHttp('POST', route('bom.preview'), [...$comboFields, 'category' => str_repeat('X', 101)]);
    $check($invalidCombo->getStatusCode() === 422 && Category::count() === $comboCount + 1,
        'An invalid category name must be rejected without adding master rows.');
    $invalidComboBom = $comboHttp('POST', route('bom.preview'), [...$comboFields, 'category' => 'do not create', 'use' => '-1']);
    $check($invalidComboBom->getStatusCode() === 422 && ! Category::where('name', 'DO NOT CREATE')->exists(),
        'An invalid BOM must not register its typed category.');

    DB::beginTransaction();
    try {
        Category::query()->delete();
        $emptyCombo = $comboHttp('GET', route('bom.create'));
        $emptyComboDom = $comboXpath($emptyCombo);
        $check($emptyCombo->getStatusCode() === 200 && $emptyComboDom->query('//input[@name="category"]')->length === 1 &&
            $emptyComboDom->query('//button[@data-category-option]')->length === 0 && str_contains($emptyCombo->getContent(), 'Ketik nama baru'),
            'BOM category input must remain usable when there are no dropdown options.');
        $emptyComboPreview = $comboHttp('POST', route('bom.preview'), [...$comboFields, 'part_no_erp' => 'SYNTH-CATEGORY-EMPTY', 'category' => 'first name']);
        $emptyComboSaved = $comboHttp('POST', route('bom.commit'), ['token' => $comboToken($emptyComboPreview), 'confirmed' => 1]);
        $check($emptyComboSaved->getStatusCode() === 302 && Category::count() === 1 && Category::firstOrFail()->name === 'FIRST NAME',
            'Saving BOM against an empty category master must create its first name.');
    } finally {
        DB::rollBack();
    }

    $comboImports = app(ImportService::class);
    $comboHeaders = array_keys(ExcelHeaderMapper::BOM);
    $comboRow = fn ($fields) => array_map(fn ($field) => $fields[$field] ?? null, array_values(ExcelHeaderMapper::BOM));
    $comboImportCount = Category::count();
    $comboBatch = $comboImports->preview('BOM', [], $workbook($comboHeaders, [
        $comboRow([...$comboFields, 'part_no_erp' => 'SYNTH-CATEGORY-IMPORT-A', 'category' => 'import name']),
        $comboRow([...$comboFields, 'part_no_erp' => 'SYNTH-CATEGORY-IMPORT-B', 'category' => 'IMPORT NAME']),
    ]));
    $comboCategoryColumn = array_search('category', array_values(ExcelHeaderMapper::bomInputFields()), true);
    $check($comboBatch->status === 'preview' && Category::count() === $comboImportCount &&
        $comboBatch->rows()->first()->normalized_values['category'] === 'IMPORT NAME' &&
        $comboBatch->rows()->first()->raw_values[$comboCategoryColumn] === 'import name',
        'Import preview must normalize category names while preserving raw text and avoiding master writes.');
    $comboImports->commit($comboBatch);
    $check(Category::count() === $comboImportCount + 1 && Category::where('name', 'IMPORT NAME')->count() === 1 &&
        BomMaster::currentMaster()->whereIn('part_no_erp', ['SYNTH-CATEGORY-IMPORT-A', 'SYNTH-CATEGORY-IMPORT-B'])->where('category', 'IMPORT NAME')->count() === 2,
        'Import commit must create a single shared master name for matching lowercase and uppercase categories.');

    $comboRollbackBatch = $comboImports->preview('BOM', [], $workbook($comboHeaders, [
        $comboRow([...$comboFields, 'part_no_erp' => 'SYNTH-CATEGORY-ROLLBACK-A', 'category' => 'rollback first']),
        $comboRow([...$comboFields, 'part_no_erp' => 'SYNTH-CATEGORY-ROLLBACK-B', 'category' => 'rollback second']),
    ]));
    $comboBomSnapshot = DB::table('bom_master')->orderBy('id')->get()->toJson();
    $comboOriginalAudit = app(AuditLogService::class);
    $app->instance(AuditLogService::class, new class extends AuditLogService
    {
        public function record(string $action, object|string $entity, ?array $before = null, ?array $after = null): AuditLog
        {
            if ($action === 'category.create' && $entity instanceof Category && $entity->name === 'ROLLBACK SECOND') {
                throw new RuntimeException('Synthetic category registration failure.');
            }

            return parent::record($action, $entity, $before, $after);
        }
    });
    try {
        $comboFailureObserved = false;
        try {
            $comboImports->commit($comboRollbackBatch);
        } catch (RuntimeException $error) {
            $comboFailureObserved = $error->getMessage() === 'Synthetic category registration failure.';
        }
        $check($comboFailureObserved && ! Category::whereIn('name', ['ROLLBACK FIRST', 'ROLLBACK SECOND'])->exists() &&
            DB::table('bom_master')->orderBy('id')->get()->toJson() === $comboBomSnapshot && $comboRollbackBatch->fresh()->status === 'preview',
            'Failed import must roll back both registered category names and all BOM rows in the batch.');
    } finally {
        $app->instance(AuditLogService::class, $comboOriginalAudit);
    }
} finally {
    DB::rollBack();
    $app->instance('env', $comboEnvironment);
    auth()->guard('web')->setUser($user->fresh());
}
