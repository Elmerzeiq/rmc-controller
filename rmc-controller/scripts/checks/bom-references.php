<?php

use App\Models\AuditLog;
use App\Models\BomMaster;
use App\Models\BomReference;
use App\Models\Supplier;
use App\Services\AuditLogService;
use App\Services\BomManagementService;
use App\Services\BomMasterService;
use App\Services\BomStatusManagementService;
use App\Services\CustomerManagementService;
use App\Services\DivisionManagementService;
use App\Services\ExcelHeaderMapper;
use App\Services\ImportService;
use App\Services\SupplierManagementService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Runs inside the parent script's private in-memory database.
$referenceEnvironment = $app->environment();
$referenceRequest = app('request');
$referenceUser = auth()->user();
$referenceAudit = app(AuditLogService::class);
$app->instance('env', 'testing');
DB::beginTransaction();
try {
    $referenceCookies = [];
    $referenceHttp = function ($method, $url, $payload = []) use ($httpKernel, &$referenceCookies) {
        $response = $httpKernel->handle(Request::create(
            $url, $method, $payload, $referenceCookies, [], ['HTTP_ACCEPT' => 'application/json'],
        ));
        foreach ($response->headers->getCookies() as $cookie) {
            $referenceCookies[$cookie->getName()] = $cookie->getValue();
        }

        return $response;
    };
    $referenceDom = function ($response) {
        $dom = new DOMDocument;
        @$dom->loadHTML($response->getContent());

        return new DOMXPath($dom);
    };
    $referenceToken = fn ($response) => $referenceDom($response)
        ->query('//input[@name="token"]')->item(0)?->getAttribute('value');
    $referenceLowercase = function (array $values): array {
        foreach (BomReference::definitions() as $field => $model) {
            if (isset($values[$field]) && is_string($values[$field])) {
                $values[$field] = mb_strtolower($values[$field]);
            }
        }

        return $values;
    };
    $referenceUppercase = function (array $values): array {
        foreach (BomReference::definitions() as $field => $model) {
            if (isset($values[$field]) && is_string($values[$field])) {
                $values[$field] = mb_strtoupper(trim($values[$field]));
            }
        }

        return $values;
    };
    $referenceServices = [
        'div' => app(DivisionManagementService::class),
        'customer' => app(CustomerManagementService::class),
        'supplier_raw' => app(SupplierManagementService::class),
        'status' => app(BomStatusManagementService::class),
    ];
    $referenceNames = [];
    foreach (BomReference::definitions() as $field => $model) {
        $resource = $model::RESOURCE;
        $label = $model::LABEL;
        $table = (new $model)->getTable();
        $check(Schema::getColumnListing($table) === ['id', 'name', 'created_at', 'updated_at']
            && Schema::hasIndex($table, ['name'], 'unique'), $label.' uses a separate unique name table.');
        auth()->guard('web')->setUser($user->fresh());
        $list = $referenceHttp('GET', route($resource.'.index'));
        $check($list->getStatusCode() === 200 && str_contains($list->getContent(), 'Master '.$label),
            $label.' master list renders.');
        $form = $referenceHttp('GET', route($resource.'.create'));
        $check($form->getStatusCode() === 200
            && $referenceDom($form)->query('//form[@action="'.route($resource.'.store').'"]//input[@name="name" and @maxlength="255" and @data-uppercase and @required]')->length === 1,
            $label.' create form exposes the required name input.');
        auth()->guard('web')->setUser($staff);
        $name = mb_strtoupper('Ref Choose '.$field);
        $check($referenceHttp('POST', route($resource.'.store'), ['name' => '  '.mb_strtolower($name).'  '])->getStatusCode() === 302,
            'Staff can create '.$label.'.');
        $record = $model::where('name', $name)->firstOrFail();
        foreach (['', '   ', str_repeat('X', 256), ['bad'], $name, mb_strtolower($name)] as $invalidName) {
            $check($referenceHttp('POST', route($resource.'.store'), ['name' => $invalidName])->getStatusCode() === 422,
                $label.' rejects blank, non-string, long and duplicate names.');
        }
        $check($referenceHttp('GET', route($resource.'.edit', $record->id))->getStatusCode() === 200,
            'Staff can open '.$label.' edit form.');
        $referenceNames[$field] = mb_strtoupper('Ref Updated '.$field);
        $check($referenceHttp('PUT', route($resource.'.update', $record->id), ['name' => ' '.$referenceNames[$field].' '])->getStatusCode() === 302
            && $record->fresh()->name === $referenceNames[$field], 'Staff can update and trim '.$label.'.');
        $check($referenceHttp('PUT', route($resource.'.update', $record->id), ['name' => $referenceNames[$field]])->getStatusCode() === 302,
            $label.' can retain its own name on update.');
        $check($referenceHttp('POST', route($resource.'.store'), ['name' => mb_strtoupper('Ref Other '.$field)])->getStatusCode() === 302,
            $label.' accepts a second distinct name.');
        $check($referenceHttp('PUT', route($resource.'.update', $record->id), ['name' => mb_strtoupper('Ref Other '.$field)])->getStatusCode() === 422,
            $label.' rejects duplicate rename.');
        $search = $referenceHttp('GET', route($resource.'.index'), ['q' => $referenceNames[$field]]);
        $check($search->getStatusCode() === 200 && str_contains($search->getContent(), $referenceNames[$field])
            && ! str_contains($search->getContent(), mb_strtoupper('Ref Other '.$field)), $label.' search filters names.');
        $check($referenceHttp('DELETE', route($resource.'.destroy', $record->id), ['confirmed' => 1])->getStatusCode() === 403,
            'Staff cannot delete '.$label.'.');
        auth()->guard('web')->setUser($viewer);
        $check($referenceHttp('GET', route($resource.'.index'))->getStatusCode() === 200
            && $referenceHttp('GET', route($resource.'.create'))->getStatusCode() === 403
            && $referenceHttp('GET', route($resource.'.edit', $record->id))->getStatusCode() === 403
            && $referenceHttp('POST', route($resource.'.store'), ['name' => 'Denied'])->getStatusCode() === 403
            && $referenceHttp('PUT', route($resource.'.update', $record->id), ['name' => 'Denied'])->getStatusCode() === 403
            && $referenceHttp('DELETE', route($resource.'.destroy', $record->id), ['confirmed' => 1])->getStatusCode() === 403,
            'Viewer can only read '.$label.'.');
        foreach ([$denied, $inactive] as $referenceDeniedUser) {
            auth()->guard('web')->setUser($referenceDeniedUser);
            $check($referenceHttp('GET', route($resource.'.index'))->getStatusCode() === 403
                && $referenceHttp('DELETE', route($resource.'.destroy', $record->id), ['confirmed' => 1])->getStatusCode() === 403,
                'Unauthorized or inactive users cannot manage '.$label.'.');
        }
        auth()->guard('web')->forgetUser();
        $check($referenceHttp('GET', route($resource.'.index'))->getStatusCode() === 401,
            'Guests cannot read '.$label.'.');
        auth()->guard('web')->setUser($user->fresh());
        $deletable = $model::where('name', mb_strtoupper('Ref Other '.$field))->firstOrFail();
        $check($referenceHttp('DELETE', route($resource.'.destroy', $deletable->id))->getStatusCode() === 422
            && $model::whereKey($deletable->id)->exists(), $label.' deletion requires confirmation.');
        $check($referenceHttp('DELETE', route($resource.'.destroy', $deletable->id), ['confirmed' => 1])->getStatusCode() === 302
            && ! $model::whereKey($deletable->id)->exists(), 'Admin can delete '.$label.'.');
        $check($referenceHttp('GET', route($resource.'.edit', 99999999))->getStatusCode() === 404,
            $label.' missing records return 404.');
    }

    $referenceFields = completeBomFixture([
        'part_no_fg_erp' => 'SYNTH-REF-FG', 'part_no_erp' => 'SYNTH-REF-MAT',
        'source' => 'LOCAL', 'use' => '1',
        'div' => 'Ref Typed Division', 'customer' => 'Ref Typed Customer',
        'supplier_raw' => 'Ref Typed Supplier', 'status' => 'Ref Typed Status',
    ]);
    $referenceFields = $referenceUppercase($referenceFields);
    $create = $referenceHttp('GET', route('bom.create'));
    $dom = $referenceDom($create);
    foreach (BomReference::definitions() as $field => $model) {
        $check($create->getStatusCode() === 200
            && $dom->query('//*[@data-master-combobox]/input[@name="'.$field.'" and @maxlength="255" and @data-uppercase]')->length === 1
            && $dom->query('//*[@data-master-combobox][input[@name="'.$field.'"]]//button[@data-master-option="'.$referenceNames[$field].'"]')->length === 1,
            $field.' offers typed input and dropdown choices from its own master.');
    }
    $preview = $referenceHttp('POST', route('bom.preview'), $referenceLowercase($referenceFields));
    $check($preview->getStatusCode() === 200, 'Typed reference values preview successfully.');
    foreach (BomReference::definitions() as $field => $model) {
        $check(! $model::where('name', $referenceFields[$field])->exists(), 'Preview does not register '.$field.'.');
    }
    $saved = $referenceHttp('POST', route('bom.commit'), ['token' => $referenceToken($preview), 'confirmed' => 1]);
    $check($saved->getStatusCode() === 302, 'BOM commit with typed master names succeeds.');
    $referenceBom = BomMaster::currentMaster()->where('part_no_erp', $referenceFields['part_no_erp'])->firstOrFail();
    $edit = $referenceHttp('GET', route('bom.edit', $referenceBom));
    foreach (BomReference::definitions() as $field => $model) {
        $check($model::where('name', $referenceFields[$field])->count() === 1
            && $referenceFields[$field] === $referenceBom->$field
            && $referenceDom($edit)->query('//input[@name="'.$field.'" and @value="'.$referenceFields[$field].'"]')->length === 1,
            'Commit registers '.$field.' once and edit retains its value and case.');
    }
    $chosenPreview = $referenceHttp('POST', route('bom.preview'), [
        ...$referenceFields, ...$referenceNames, 'bom_id' => $referenceBom->id,
    ]);
    $chosen = $referenceHttp('POST', route('bom.commit'), ['token' => $referenceToken($chosenPreview), 'confirmed' => 1]);
    $chosenBom = BomMaster::currentMaster()->where('part_no_erp', $referenceFields['part_no_erp'])->firstOrFail();
    $revisionAudit = AuditLog::where('action', 'bom.revise')->latest('id')->first();
    $check($chosen->getStatusCode() === 302 && $chosenBom->id === $referenceBom->id
        && $referenceBom->fresh()->is_current
        && $revisionAudit->before['customer'] === $referenceFields['customer']
        && $revisionAudit->after['customer'] === $referenceNames['customer'],
        'Selecting existing reference names updates the BOM row in place.');
    foreach (BomReference::definitions() as $field => $model) {
        $check($model::where('name', $referenceNames[$field])->count() === 1
            && $referenceNames[$field] === $chosenBom->$field
            && $referenceBom->fresh()->$field === $referenceNames[$field],
            'Existing '.$field.' is reused and the active BOM is updated.');
        $invalid = $referenceHttp('POST', route('bom.preview'), [...$referenceFields, $field => str_repeat('X', 256)]);
        $check($invalid->getStatusCode() === 422, 'BOM rejects an overlength '.$field.'.');
    }

    $imports = app(ImportService::class);
    $row = fn ($fields) => array_map(fn ($field) => $fields[$field] ?? null, array_values(ExcelHeaderMapper::BOM));
    $importNames = [
        'div' => 'Ref Import Division', 'customer' => 'Ref Import Customer',
        'supplier_raw' => 'Ref Import Supplier', 'status' => 'Ref Import Status',
    ];
    $importNames = $referenceUppercase($importNames);
    $batch = $imports->preview('BOM', [], $workbook(array_keys(ExcelHeaderMapper::BOM), [
        $row($referenceLowercase([...$referenceFields, ...$importNames, 'part_no_erp' => 'SYNTH-REF-IMPORT-A'])),
        $row([...$referenceFields, ...$importNames, 'part_no_erp' => 'SYNTH-REF-IMPORT-B']),
    ]));
    $check($batch->status === 'preview', 'Import accepts typed values for all reference masters.');
    foreach (BomReference::definitions() as $field => $model) {
        $check(! $model::where('name', $importNames[$field])->exists(), 'Import preview does not register '.$field.'.');
    }
    foreach (BomReference::definitions() as $field => $model) {
        $first = $batch->rows()->orderBy('line_number')->firstOrFail();
        $column = array_search($field, array_values(ExcelHeaderMapper::bomInputFields()), true);
        $check($first->normalized_values[$field] === $importNames[$field]
            && $first->raw_values[$column] === mb_strtolower($importNames[$field]),
            'Import preview uppercases '.$field.' and preserves the raw workbook text.');
    }
    $imports->commit($batch);
    foreach (BomReference::definitions() as $field => $model) {
        $check($model::where('name', $importNames[$field])->count() === 1,
            'Import commit reuses one '.$field.' name for multiple BOM rows.');
    }

    $rollbackNames = [
        'div' => 'Ref Rollback Division', 'customer' => 'Ref Rollback Customer',
        'supplier_raw' => 'Ref Rollback Supplier', 'status' => 'Ref Rollback Status',
    ];
    $rollbackNames = $referenceUppercase($rollbackNames);
    $rollbackBatch = $imports->preview('BOM', [], $workbook(array_keys(ExcelHeaderMapper::BOM), [
        $row([...$referenceFields, ...$rollbackNames, 'part_no_erp' => 'SYNTH-REF-ROLLBACK-A']),
        $row([...$referenceFields, ...$rollbackNames, 'part_no_erp' => 'SYNTH-REF-ROLLBACK-B']),
    ]));
    $bomSnapshot = DB::table('bom_master')->orderBy('id')->get()->toJson();
    $auditCount = AuditLog::count();
    $revision = app(BomMasterService::class)->revision();
    $app->instance(AuditLogService::class, new class extends AuditLogService
    {
        public function record(string $action, object|string $entity, ?array $before = null, ?array $after = null): AuditLog
        {
            if ($action === 'import.commit') {
                throw new RuntimeException('Synthetic reference commit failure.');
            }

            return parent::record($action, $entity, $before, $after);
        }
    });
    $failure = false;
    try {
        $imports->commit($rollbackBatch);
    } catch (RuntimeException $e) {
        $failure = $e->getMessage() === 'Synthetic reference commit failure.';
    } finally {
        $app->instance(AuditLogService::class, $referenceAudit);
    }
    $check($failure && $bomSnapshot === DB::table('bom_master')->orderBy('id')->get()->toJson()
        && $rollbackBatch->fresh()->status === 'preview' && AuditLog::count() === $auditCount
        && app(BomMasterService::class)->revision() === $revision,
        'Failed import rolls back BOM rows, batch state, audit and master revision.');
    foreach (BomReference::definitions() as $field => $model) {
        $check(! $model::where('name', $rollbackNames[$field])->exists(),
            'Failed import also rolls back registered '.$field.'.');
    }

    foreach (BomReference::definitions() as $field => $model) {
        $record = $model::where('name', $referenceNames[$field])->firstOrFail();
        $referenceServices[$field]->save(['name' => 'Ref Renamed '.$field], $record->id);
        $referenceServices[$field]->delete($record->id);
        $check($chosenBom->fresh()->$field === $referenceNames[$field],
            'Editing/deleting a '.$field.' dropdown name preserves BOM text.');
    }

    $blankCounts = [];
    foreach (BomReference::definitions() as $field => $model) {
        $blankCounts[$field] = $model::count();
        $check($referenceHttp('GET', route($model::RESOURCE.'.edit', 'invalid'))->getStatusCode() === 404,
            'Non-numeric '.$field.' record paths return 404.');
    }
    $blankPreview = $referenceHttp('POST', route('bom.preview'), [
        ...$referenceFields, 'part_no_erp' => 'SYNTH-REF-BLANK',
        'div' => '', 'customer' => null, 'supplier_raw' => '', 'status' => '   ',
    ]);
    $blankCommit = $referenceHttp('POST', route('bom.commit'), ['token' => $referenceToken($blankPreview), 'confirmed' => 1]);
    $check($blankPreview->getStatusCode() === 422 && $blankCommit->getStatusCode() === 422,
        'All four reference fields are required.');
    foreach (BomReference::definitions() as $field => $model) {
        $check($blankCounts[$field] === $model::count(), 'Blank '.$field.' does not create a master name.');
    }

    DB::beginTransaction();
    try {
        foreach (BomReference::definitions() as $model) {
            $model::query()->delete();
        }
        $empty = $referenceHttp('GET', route('bom.create'));
        $emptyDom = $referenceDom($empty);
        $check($empty->getStatusCode() === 200 && $emptyDom->query('//*[@data-master-combobox][input[@name!="unit"]]//button[@data-master-option]')->length === 0
            && $emptyDom->query('//*[@data-master-combobox]/input')->length === 5,
            'Typed input works when all reference masters are empty.');
        $emptyPreview = $referenceHttp('POST', route('bom.preview'), [
            ...$referenceFields, 'part_no_erp' => 'SYNTH-REF-EMPTY',
        ]);
        $emptyCommit = $referenceHttp('POST', route('bom.commit'), ['token' => $referenceToken($emptyPreview), 'confirmed' => 1]);
        $check($emptyCommit->getStatusCode() === 302, 'BOM can populate all four initially empty masters.');
        foreach (BomReference::definitions() as $field => $model) {
            $check($model::count() === 1 && $model::firstOrFail()->name === $referenceFields[$field],
                'Saving into an empty '.$field.' master registers its first name.');
        }
    } finally {
        DB::rollBack();
    }

    DB::beginTransaction();
    try {
        $legacy = app(BomManagementService::class)->save(completeBomFixture([
            ...$referenceFields, 'part_no_fg_erp' => 'SYNTH-REF-LEGACY-FG',
            'part_no_erp' => 'SYNTH-REF-LEGACY-MAT', 'supplier_raw' => 'REF LEGACY SUPPLIER',
        ]), app(BomMasterService::class)->revision());
        // Simulate data written before automatic capitals existed.
        DB::table('bom_master')->where('id', $legacy->id)->update(['supplier_raw' => 'Ref Legacy Supplier']);
        $legacyName = Supplier::where('name', 'REF LEGACY SUPPLIER')->firstOrFail();
        DB::table('suppliers')->where('id', $legacyName->id)->update(['name' => 'Ref Legacy Supplier']);
        $check($referenceHttp('POST', route('suppliers.store'), ['name' => 'ref legacy supplier'])->getStatusCode() === 422,
            'A legacy mixed-case master name blocks duplicate names in any capitalization.');
        $options = app(SupplierManagementService::class)->options();
        $check(in_array('REF LEGACY SUPPLIER', $options, true),
            'Legacy names appear in uppercase in the dropdown.');
        $legacyFields = $legacy->fresh()->only(array_values(ExcelHeaderMapper::bomInputFields()));
        $reject(fn () => app(BomManagementService::class)->save(
            completeBomFixture([...$legacyFields, 'supplier_raw' => 'ref legacy supplier']),
            app(BomMasterService::class)->revision(),
        ), 'Capitalization alone cannot bypass duplicate manual BOM validation.');
        $legacyBatch = $imports->preview('BOM', [], $workbook(array_keys(ExcelHeaderMapper::BOM), [
            $row($referenceLowercase($legacyFields)),
            $row($referenceUppercase($legacyFields)),
        ]));
        $check($legacyBatch->status === 'preview'
            && $legacyBatch->summary['bom_grouping']['effective_rows'] === 1
            && $legacyBatch->summary['bom_grouping']['duplicate_rows'] === 1
            && $legacyBatch->rows()->firstOrFail()->differences['before']['supplier_raw'] === 'Ref Legacy Supplier',
            'Import matches the legacy identity and combines rows differing only in reference capitals.');
        $imports->commit($legacyBatch);
        $check($legacy->fresh()->is_current && $legacy->fresh()->supplier_raw === 'Ref Legacy Supplier'
            && BomMaster::currentMaster()->where('part_no_erp', 'SYNTH-REF-LEGACY-MAT')->count() === 1
            && BomMaster::currentMaster()->where('part_no_erp', 'SYNTH-REF-LEGACY-MAT')->value('supplier_raw') === 'Ref Legacy Supplier',
            'An import differing only by supplier capitalization preserves the existing current BOM row.');
        $check($legacyName->fresh()->name === 'REF LEGACY SUPPLIER'
            && Supplier::whereRaw('UPPER(name) = ?', ['REF LEGACY SUPPLIER'])->count() === 1,
            'Registering a legacy master name updates its capitalization without creating another master.');
    } finally {
        DB::rollBack();
    }

    // Verify upgrade backfill/rollback with populated BOM, including historic versions.
    DB::beginTransaction();
    try {
        $migration = require dirname(__DIR__, 2).'/database/migrations/2026_11_24_000001_create_bom_reference_masters.php';
        $snapshot = DB::table('bom_master')->orderBy('id')->get()->toJson();
        $migration->down();
        foreach (BomReference::definitions() as $model) {
            $check(! Schema::hasTable((new $model)->getTable()), 'Migration rollback removes only reference master tables.');
        }
        $migration->up();
        foreach (BomReference::definitions() as $field => $model) {
            $expected = BomMaster::pluck($field)->map(fn ($name) => trim((string) $name))
                ->filter(fn ($name) => $name !== '')->unique()->sort()->values()->all();
            $actual = $model::pluck('name')->sort()->values()->all();
            $check($expected === $actual, 'Migration backfills unique nonempty '.$field.' names.');
        }
        $check($snapshot === DB::table('bom_master')->orderBy('id')->get()->toJson(),
            'Migration upgrade and rollback never rewrite BOM values or history.');
    } finally {
        DB::rollBack();
    }
} finally {
    $app->instance(AuditLogService::class, $referenceAudit);
    DB::rollBack();
    $app->instance('env', $referenceEnvironment);
    $app->instance('request', $referenceRequest);
    auth()->guard('web')->setUser($referenceUser ?? $user->fresh());
}
