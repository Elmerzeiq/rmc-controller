<?php

use App\Models\BomMaster;
use App\Models\Category;
use App\Models\ImportBatch;
use App\Models\PlanningState;
use App\Models\SalesOrderQuantity;
use App\Services\BomMasterService;
use App\Services\ExcelHeaderMapper;
use App\Services\ImportService;
use App\Services\SalesOrderManualService;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

(function () use ($app, $httpKernel, $user, $check, $reject, $workbook) {
    $previousUser = auth()->user();
    $previousRequest = app('request');
    DB::beginTransaction();
    try {
        auth()->guard('web')->setUser($user->fresh());
        $cookies = [];
        $http = function ($method, $url, $payload = [], $files = []) use ($httpKernel, &$cookies) {
            $response = $httpKernel->handle(Request::create($url, $method, $payload, $cookies, $files, ['HTTP_ACCEPT' => 'application/json']));
            foreach ($response->headers->getCookies() as $cookie) {
                $cookies[$cookie->getName()] = $cookie->getValue();
            }

            return $response;
        };
        $dom = function ($response) {
            $document = new DOMDocument;
            @$document->loadHTML($response->getContent());

            return new DOMXPath($document);
        };
        $token = fn ($response) => $dom($response)->query('//input[@name="token"]')->item(0)?->getAttribute('value');
        $bom = completeBomFixture([
            'part_no_fg_erp' => 'REQUIRED-FG', 'part_no_erp' => 'REQUIRED-MAT', 'part_no_old' => 'REQUIRED-OLD',
            'div' => 'REQUIRED DIV', 'customer' => 'REQUIRED CUSTOMER',
            'supplier_raw' => 'REQUIRED SUPPLIER', 'category' => 'REQUIRED CATEGORY',
            'use' => 0, 'price' => 0, 'snp' => 1, 'rasio_ng' => 0,
        ]);
        $master = app(BomMasterService::class);
        $imports = app(ImportService::class);
        $mapper = app(ExcelHeaderMapper::class);
        $bomColumns = ExcelHeaderMapper::bomInputFields();
        $bomRow = fn ($values) => array_map(fn ($field) => $values[$field] ?? null, array_values($bomColumns));
        $headers = array_keys($bomColumns);
        $values = $bomRow($bom);
        $preview = $imports->preview('BOM', [], $workbook(
            ['Extra', ...$headers, 'VALIDASI SO', 'Dec-48'],
            [[null, ...$values, 'discard', 4], ['Unmapped only']],
        ));
        $check($preview->status === 'preview' && $preview->headers === $headers &&
            $preview->summary['ignored_column_count'] === 3 && $preview->rows()->count() === 1 &&
            $preview->rows()->firstOrFail()->raw_values === $values,
            'BOM stores only mapped values and drops rows with data solely in ignored columns.');

        $batchCount = ImportBatch::count();
        $archivesBefore = Storage::disk('local')->allFiles('imports');
        $failedHeaderIds = [];
        $masterCountBefore = BomMaster::count();
        foreach ([['Tidak cocok'], array_slice($headers, 1), [...$headers, $headers[0]]] as $badHeaders) {
            $path = $workbook($badHeaders, [array_fill(0, count($badHeaders), 'ignored')]);
            $upload = new UploadedFile($path, 'bad-headers.xlsx', null, null, true);
            $response = $http('POST', route('imports.bom.preview'), [], ['file' => $upload]);
            $check($response->getStatusCode() === 302, 'BOM upload queues workbook header validation.');
            $queued = ImportBatch::where('type', 'BOM')->latest('id')->firstOrFail();
            $failedHeaderIds[] = $queued->id;
            $job = new \App\Jobs\ProcessBomImport($queued->id, 'preview');
            try { $job->handle(app(\App\Services\BomMasterImportService::class)); }
            catch (\Illuminate\Validation\ValidationException $e) { $job->failed($e); }
            $check($queued->fresh()->status === 'failed' && $queued->fresh()->failure_message,
                'Worker rejects unrelated, missing or duplicate BOM headers visibly.');
        }
        $check(ImportBatch::count() === $batchCount + 3
            && count(Storage::disk('local')->allFiles('imports')) === count($archivesBefore) + 3
            && ! \App\Models\ImportBatchRow::whereIn('import_batch_id', $failedHeaderIds)->exists()
            && BomMaster::count() === $masterCountBefore,
            'Failed queued headers retain original files and failure history without preview rows or master writes.');

        $create = $http('GET', route('bom.create'));
        $bomCount = BomMaster::count();
        $categoryCount = Category::count();
        foreach ($bomColumns as $label => $field) {
            if ($field === 'price') {
                $priceDom = new DOMDocument; @$priceDom->loadHTML($create->getContent());
                $check((new DOMXPath($priceDom))->query('//input[@name="price" and @required]')->length === 0, 'BOM price field is optional.');
                $missingPrice = $bom; unset($missingPrice['price']);
                foreach ([$missingPrice, [...$bom, 'price' => null], [...$bom, 'price' => '   ']] as $optional) {
                    $response = $http('POST', route('bom.preview'), $optional);
                    $check($response->getStatusCode() === 200 && $master->values($optional)['price'] === null, 'Blank BOM prices are accepted without converting to zero.');
                }
                continue;
            }
            if ($field === 'ukuran_material') {
                $check($create->getStatusCode() === 200
                    && $dom($create)->query('//form[@action="'.route('bom.preview').'"]//*[@name="'.$field.'" and not(@required)]')->length === 1,
                    'The BOM form permits an empty material size.');
                $missing = $bom;
                unset($missing[$field]);
                foreach ([$missing, [...$bom, $field => null], [...$bom, $field => '   ']] as $optional) {
                    $response = $http('POST', route('bom.preview'), $optional);
                    $check($response->getStatusCode() === 200 && $master->values($optional)[$field] === null,
                        'Missing, null and whitespace material sizes are accepted by HTTP and service validation.');
                }
                foreach ([null, '   '] as $emptySize) {
                    $batch = $imports->preview('BOM', [], $workbook(array_keys($bomColumns), [$bomRow([...$bom, $field => $emptySize])]));
                    $check($batch->status === 'preview' && $batch->rows()->firstOrFail()->normalized_values[$field] === null,
                        'BOM import accepts blank material size as NULL.');
                }
                foreach ([0, -1, '1.5', 'invalid', 4294967296] as $badSize) {
                    $invalid = [...$bom, $field => $badSize];
                    $response = $http('POST', route('bom.preview'), $invalid);
                    $check($response->getStatusCode() === 422, 'Optional material size still rejects invalid nonempty HTTP values.');
                    $reject(fn () => $master->values($invalid), 'Optional material size still validates nonempty service values.');
                    $batch = $imports->preview('BOM', [], $workbook(array_keys($bomColumns), [$bomRow($invalid)]));
                    $check($batch->status === 'invalid', 'Optional material size still rejects invalid nonempty import values.');
                }
                $headers = array_keys(array_filter($bomColumns, fn ($value) => $value !== $field));
                $check($mapper->map($headers, 'BOM', [])['errors'] !== [], 'The optional material size still has a required workbook header.');

                continue;
            }
            $check($create->getStatusCode() === 200
                && $dom($create)->query('//form[@action="'.route('bom.preview').'"]//*[@name="'.$field.'" and @required]')->length === 1,
                'The BOM form requires '.$label.'.');
            $missing = $bom;
            unset($missing[$field]);
            foreach ([$missing, [...$bom, $field => '   ']] as $invalid) {
                $response = $http('POST', route('bom.preview'), $invalid);
                $errors = json_decode($response->getContent(), true)['errors'] ?? [];
                $check($response->getStatusCode() === 422 && isset($errors[$field]), 'BOM HTTP validation rejects missing/blank '.$label.'.');
                $reject(fn () => $master->values($invalid), 'BOM service validation rejects missing/blank '.$label.'.');
            }
            $batch = $imports->preview('BOM', [], $workbook(array_keys($bomColumns), [$bomRow([...$bom, $field => null])]));
            $check($batch->status === 'invalid' && $batch->failed_rows === 1, 'BOM import rejects blank '.$label.'.');
            $headers = array_keys(array_filter($bomColumns, fn ($value) => $value !== $field));
            $check($mapper->map($headers, 'BOM', [])['errors'] !== [], 'BOM imports require the '.$label.' header.');
        }
        $check(BomMaster::count() === $bomCount && Category::count() === $categoryCount,
            'Incomplete BOM previews never create BOM versions or master categories.');
        foreach (['0', '-1', '1.5', '0,5', 'abc'] as $invalidSnp) {
            $invalid = [...$bom, 'snp' => $invalidSnp];
            $response = $http('POST', route('bom.preview'), $invalid);
            $check($response->getStatusCode() === 422 && isset(json_decode($response->getContent(), true)['errors']['snp']),
                'BOM HTTP rejects invalid SNP: '.$invalidSnp);
            $reject(fn () => $master->values($invalid), 'BOM service rejects invalid SNP: '.$invalidSnp);
            $batch = $imports->preview('BOM', [], $workbook(array_keys($bomColumns), [$bomRow($invalid)]));
            $check($batch->status === 'invalid' && $batch->failed_rows === 1, 'BOM Excel rejects invalid SNP: '.$invalidSnp);
        }
        foreach (['1', '25', '1.000000'] as $validSnp) {
            $response = $http('POST', route('bom.preview'), [...$bom, 'snp' => $validSnp, 'price' => null]);
            $check($response->getStatusCode() === 200 && $master->values([...$bom, 'snp' => $validSnp])['snp'] === bcadd($validSnp, '0', 6),
                'Positive integer SNP accepts empty optional price: '.$validSnp);
        }
        $valid = $http('POST', route('bom.preview'), $bom);
        $check($valid->getStatusCode() === 200, 'A complete BOM accepts zero USE, price and ratio with positive integer SNP.');
        $saved = $http('POST', route('bom.commit'), ['token' => $token($valid), 'confirmed' => 1]);
        $item = BomMaster::currentMaster()->where('part_no_erp', 'REQUIRED-MAT')->firstOrFail();
        $check($saved->getStatusCode() === 302 && $item->use === '0' && $item->price === '0.000000',
            'Saving complete BOM preserves zero values.');
        $edit = $http('GET', route('bom.edit', $item));
        foreach ($bomColumns as $label => $field) {
            $required = in_array($field, ['ukuran_material', 'price'], true) ? 'not(@required)' : '@required';
            $check($edit->getStatusCode() === 200 && $dom($edit)->query('//*[@name="'.$field.'" and '.$required.']')->length === 1,
                'The BOM edit form uses the correct required rule for '.$label.'.');
        }
        $legacy = $item->replicate();
        $legacy->fill([
            'part_no_fg_erp' => 'REQUIRED-LEGACY-FG', 'part_no_erp' => 'REQUIRED-LEGACY-MAT',
            'category' => null, 'ukuran_material' => null,
        ])->save();
        $validImport = $imports->preview('BOM', [], $workbook(array_keys($bomColumns), [
            $bomRow([...$bom, 'part_no_erp' => 'REQUIRED-IMPORT-MAT']),
        ]));
        $check($validImport->status === 'preview', 'A complete BOM workbook does not require automatic VALIDASI SO.');
        $check(str_contains(implode(' ', $validImport->rows()->firstOrFail()->warnings), 'belum lengkap'),
            'Preview explains why an incomplete legacy peer will not be changed automatically.');
        $imports->commit($validImport);
        $check($legacy->fresh()->is_current && $legacy->fresh()->category === null && $legacy->fresh()->ukuran_material === null,
            'A complete new import succeeds without rewriting an incomplete legacy BOM.');
        $tamperedBom = $imports->preview('BOM', [], $workbook(array_keys($bomColumns), [
            $bomRow([...$bom, 'part_no_erp' => 'REQUIRED-TAMPER-MAT']),
        ]));
        $row = $tamperedBom->rows()->firstOrFail();
        $row->update(['normalized_values' => [...$row->normalized_values, 'category' => null]]);
        $snapshot = BomMaster::count();
        $reject(fn () => $imports->commit($tamperedBom), 'BOM commit revalidates required fields from stored previews.');
        $check(BomMaster::count() === $snapshot, 'A rejected BOM commit leaves all BOM versions untouched.');

        $optionalBom = [...$bom, 'part_no_erp' => 'OPTIONAL-SIZE-MAT', 'part_no_old' => 'OPTIONAL-SIZE-OLD',
            'ukuran_material' => null, 'use' => 2, 'rasio_ng' => '1.1'];
        $optionalPreview = $http('POST', route('bom.preview'), $optionalBom);
        $check($optionalPreview->getStatusCode() === 200, 'A BOM with no material size previews successfully.');
        $optionalSaved = $http('POST', route('bom.commit'), ['token' => $token($optionalPreview), 'confirmed' => 1]);
        $optionalItem = BomMaster::currentMaster()->where('part_no_erp', 'OPTIONAL-SIZE-MAT')->firstOrFail();
        $check($optionalSaved->getStatusCode() === 302 && $optionalItem->ukuran_material === null,
            'Manual commit stores an empty material size as NULL.');
        $manager = app(\App\Services\BomManagementService::class);
        $manager->save([...$optionalBom, 'bom_id' => $optionalItem->id, 'ukuran_material' => 5], $master->revision());
        $cleared = $manager->save([...$optionalBom, 'bom_id' => $optionalItem->id], $master->revision());
        $check($cleared->ukuran_material === null, 'Editing can clear a material size when no matching size donor exists.');
        $optionalImport = $imports->preview('BOM', [], $workbook(array_keys($bomColumns), [
            $bomRow([...$optionalBom, 'part_no_erp' => 'OPTIONAL-IMPORT-MAT', 'part_no_old' => 'OPTIONAL-IMPORT-OLD']),
        ]));
        $check($optionalImport->status === 'preview', 'An import with optional size previews successfully.');
        $imports->commit($optionalImport);
        $check(BomMaster::currentMaster()->where('part_no_erp', 'OPTIONAL-IMPORT-MAT')->firstOrFail()->ukuran_material === null,
            'Import commit also stores an empty size as NULL.');
        $conversion = app(\App\Services\BomConversionService::class);
        $check($conversion->requirement('10', $cleared->use, $cleared->rasio_ng, $cleared->ukuran_material) === '22.000000'
            && $conversion->requirement('10', '2', '1.1', 5) === '4.400000'
            && $conversion->requirement('10', '2', '0', null) === '20.000000',
            'Forecast skips only the size division when NULL and preserves USE and RASIO NG rules.');

        $so = completeSoFixture([
            'revision' => PlanningState::current()->revision, 'mode' => 'upsert',
            'base_month' => '2048-11', 'end_month' => '2048-12',
            'customer_code' => 'REQUIRED-CUST', 'erp_no' => 'REQUIRED-FG',
            'quantities' => ['2048-11-01' => 0, '2048-12-01' => 0],
        ]);
        $manual = app(SalesOrderManualService::class);
        $soForm = $http('GET', route('sales-orders.create'), ['base_month' => '2048-11', 'end_month' => '2048-12']);
        foreach (ExcelHeaderMapper::SO as $label => $field) {
            $check($soForm->getStatusCode() === 200 && $dom($soForm)->query('//*[@name="'.$field.'" and @required]')->length === 1,
                'The SO form requires '.$label.'.');
            $missing = $so;
            unset($missing[$field]);
            foreach ([$missing, [...$so, $field => '   ']] as $invalid) {
                $response = $http('POST', route('sales-orders.preview'), $invalid);
                $errors = json_decode($response->getContent(), true)['errors'] ?? [];
                $check($response->getStatusCode() === 422 && isset($errors[$field]), 'SO HTTP validation rejects missing/blank '.$label.'.');
                $reject(fn () => $manual->validate($invalid), 'SO service validation rejects missing/blank '.$label.'.');
            }
        }
        foreach (array_keys($so['quantities']) as $month) {
            $check($dom($soForm)->query('//input[@name="quantities['.$month.']" and not(@required) and @value="0"]')->length === 1,
                'Each selected SO month starts at zero and permits an empty input.');
            $missing = $so;
            unset($missing['quantities'][$month]);
            foreach ([$missing, [...$so, 'quantities' => [...$so['quantities'], $month => '   ']]] as $empty) {
                $response = $http('POST', route('sales-orders.preview'), $empty);
                $check($response->getStatusCode() === 200 && $response->original->getData()['quantities'][$month] === '0.000000',
                    'Missing and blank SO quantities preview as zero.');
                $check($manual->validate($empty)['quantities'][$month] === '0.000000',
                    'The SO service also resolves each missing or blank selected month to zero.');
            }
        }
        foreach ([
            [...$so, 'quantities' => []],
            [...$so, 'quantities' => null],
            array_diff_key($so, ['quantities' => true]),
        ] as $empty) {
            $response = $http('POST', route('sales-orders.preview'), $empty);
            $check($response->getStatusCode() === 200 && $response->original->getData()['quantities'] === $manual->validate($so)['quantities'],
                'An empty or absent quantity payload becomes zero for every selected month.');
        }
        foreach ([-1, '1.5', '0,4', 'invalid', ['invalid']] as $badQuantity) {
            $response = $http('POST', route('sales-orders.preview'), [
                ...$so, 'quantities' => [...$so['quantities'], '2048-11-01' => $badQuantity],
            ]);
            $check($response->getStatusCode() === 422, 'Negative, malformed and non-scalar quantities are rejected instead of becoming zero.');
        }
        $outside = $http('POST', route('sales-orders.preview'), [...$so, 'quantities' => ['2049-01-01' => 0]]);
        $check($outside->getStatusCode() === 422, 'A quantity outside the selected month range is still rejected.');
        $zeroPreview = $http('POST', route('sales-orders.preview'), $so);
        $check($zeroPreview->getStatusCode() === 200, 'A complete SO accepts explicit zero for every selected month.');
        $zeroSaved = $http('POST', route('sales-orders.commit'), ['token' => $token($zeroPreview), 'confirmed' => 1]);
        $check($zeroSaved->getStatusCode() === 302 && SalesOrderQuantity::current()->whereHas('row', fn ($q) => $q->where('erp_no', 'REQUIRED-FG'))->count() === 2,
            'Saving SO stores zero quantities for both required months.');

        $manual->save([
            ...$so, 'revision' => PlanningState::current()->revision,
            'quantities' => ['2048-11-01' => 7, '2048-12-01' => 11],
        ], $master->revision());
        $manual->save([
            ...$so, 'revision' => PlanningState::current()->revision,
            'base_month' => '2049-01', 'end_month' => '2049-01',
            'quantities' => ['2049-01-01' => 15],
        ], $master->revision());
        $manual->save([
            ...$so, 'revision' => PlanningState::current()->revision,
            'quantities' => ['2048-11-01' => null, '2048-12-01' => '   '],
        ], $master->revision());
        $savedQuantity = fn ($month) => SalesOrderQuantity::current()
            ->whereHas('row', fn ($q) => $q->where('erp_no', 'REQUIRED-FG')->where('destination', 'A'))
            ->whereHas('period', fn ($q) => $q->whereDate('month', $month))->sum('quantity');
        $check($savedQuantity('2048-11-01') == 0 && $savedQuantity('2048-12-01') == 0,
            'Blank quantities replace existing positive quantities with zero in the selected range.');
        $check($savedQuantity('2049-01-01') == 15,
            'Replacing selected blank months with zero leaves months outside the range unchanged.');
        foreach (['continue', 'revise'] as $mode) {
            $start = $mode === 'continue' ? '2071-01' : '2048-11';
            $end = $mode === 'continue' ? '2071-02' : '2048-12';
            $context = $manual->validate([
                ...$so, 'mode' => $mode, 'revision' => PlanningState::current()->revision,
                'base_month' => $start, 'end_month' => $end, 'quantities' => [],
            ]);
            $check(count($context['quantities']) === 2
                && count(array_filter($context['quantities'], fn ($value) => $value !== '0.000000')) === 0,
                'Empty monthly quantities become zero in manual '.$mode.' mode.');
            $batch = $imports->preview('SO', ['mode' => $mode, 'base_month' => $start, 'end_month' => $end], $workbook(array_keys(ExcelHeaderMapper::SO), [
                array_map(fn ($field) => [...$so, 'destination' => 'ZERO-'.$mode][$field], array_values(ExcelHeaderMapper::SO)),
            ]));
            $check($batch->status === 'preview'
                && count($batch->rows()->firstOrFail()->normalized_values['months']) === 2,
                'Missing selected month columns become zero in import '.$mode.' mode.');
        }
        $soHeaders = [...array_keys(ExcelHeaderMapper::SO), 'Nov-48', 'Dec-48'];
        $soRow = fn ($values, $quantities = [0, 0]) => [...array_map(fn ($field) => $values[$field] ?? null, array_values(ExcelHeaderMapper::SO)), ...$quantities];
        $importData = ['mode' => 'upsert', 'base_month' => '2048-11', 'end_month' => '2048-12'];
        $check(\Illuminate\Support\Facades\Schema::getColumnType('sales_order_quantities', 'quantity') === 'integer',
            'Fresh SQLite SO quantity storage is integer.');
        DB::beginTransaction();
        try {
            foreach ([['1.4', '1'], ['1.5', '2'], ['1,6', '2'], ['0.4', '0'], ['0.5', '1']] as $index => [$incoming, $expected]) {
                $identity = [...$so, 'destination' => 'SO-INTEGER-'.$index];
                $batch = $imports->preview('SO', $importData, $workbook($soHeaders, [$soRow($identity, [$incoming, 0])]));
                $check($batch->status === 'preview' && $batch->rows()->firstOrFail()->normalized_values['months']['2048-11-01']['quantity'] === bcadd($expected, '0', 6),
                    'SO Excel preview rounds to integer: '.$incoming);
                $imports->commit($batch);
                $stored = SalesOrderQuantity::current()->whereHas('row', fn ($query) => $query->where('destination', $identity['destination']))
                    ->whereHas('period', fn ($query) => $query->whereDate('month', '2048-11-01'))->firstOrFail();
                $check($stored->quantity === bcadd($expected, '0', 6), 'SO commit stores the exact rounded preview quantity.');
            }
            $tampered = $imports->preview('SO', $importData, $workbook($soHeaders, [$soRow([...$so, 'destination' => 'SO-TAMPER-INTEGER'], [3, 0])]));
            $previewRow = $tampered->rows()->firstOrFail();
            $values = $previewRow->normalized_values;
            $values['months']['2048-11-01']['quantity'] = '3.5';
            $previewRow->update(['normalized_values' => $values]);
            $before = SalesOrderQuantity::count();
            $reject(fn () => $imports->commit($tampered), 'SO commit rejects a fractional tampered preview.');
            $check(SalesOrderQuantity::count() === $before, 'Rejected fractional preview does not write quantities.');
        } finally {
            DB::rollBack();
        }
        $soWithExtra = $imports->preview('SO', $importData, $workbook(
            ['Extra', ...$soHeaders, 'Jan-49'],
            [['discard', ...$soRow($so, [3, 4]), 99]],
        ));
        $check($soWithExtra->status === 'preview' && $soWithExtra->headers === $soHeaders &&
            $soWithExtra->rows()->firstOrFail()->raw_values === $soRow($so, [3, 4]),
            'SO excludes unknown columns and unselected months from stored preview rows.');
        foreach (ExcelHeaderMapper::SO as $label => $field) {
            $batch = $imports->preview('SO', $importData, $workbook($soHeaders, [$soRow([...$so, $field => null])]));
            $check($batch->status === 'invalid' && $batch->failed_rows === 1, 'SO Excel requires '.$label.'.');
        }
        foreach ([[null, 0], [0, '   ']] as $quantities) {
            $batch = $imports->preview('SO', $importData, $workbook($soHeaders, [$soRow($so, $quantities)]));
            $check($batch->status === 'preview'
                && $batch->rows()->firstOrFail()->normalized_values['months']['2048-11-01']['quantity'] === '0.000000'
                && $batch->rows()->firstOrFail()->normalized_values['months']['2048-12-01']['quantity'] === '0.000000',
                'SO Excel normalizes blank selected-month quantities to zero.');
            $imports->commit($batch);
        }
        $noMonths = $imports->preview('SO', $importData, $workbook(array_keys(ExcelHeaderMapper::SO), [
            array_map(fn ($field) => [...$so, 'destination' => 'MISSING-HEADERS'][$field], array_values(ExcelHeaderMapper::SO)),
        ]));
        $check($noMonths->status === 'preview'
            && count($noMonths->rows()->firstOrFail()->normalized_values['months']) === 2,
            'Missing selected-month columns become zero quantities in preview.');
        $imports->commit($noMonths);
        $check(SalesOrderQuantity::current()->whereHas('row', fn ($q) => $q->where('destination', 'MISSING-HEADERS'))->count() === 2,
            'Missing month columns create explicit zero quantities when committed.');
        foreach (['part_no', 'months'] as $field) {
            $batch = $imports->preview('SO', $importData, $workbook($soHeaders, [$soRow([...$so, 'destination' => 'TAMPER-'.$field])]));
            $check($batch->status === 'preview', 'A complete SO workbook previews successfully.');
            $row = $batch->rows()->firstOrFail();
            $values = $row->normalized_values;
            unset($values[$field]);
            $row->update(['normalized_values' => $values]);
            $count = SalesOrderQuantity::count();
            $reject(fn () => $imports->commit($batch), 'SO commit revalidates required identities and every selected month.');
            $check(SalesOrderQuantity::count() === $count, 'A rejected SO commit leaves saved quantities untouched.');
        }
    } finally {
        DB::rollBack();
        $app->instance('request', $previousRequest);
        auth()->guard('web')->setUser($previousUser ?? $user->fresh());
    }
})();
