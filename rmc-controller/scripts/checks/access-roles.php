<?php

use App\Models\A3DailyValue;
use App\Models\Permission;
use App\Models\ImportBatch;
use App\Models\PlanningPeriod;
use App\Models\PlanningState;
use App\Models\Role;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\A3ReportService;
use App\Services\BomManagementService;
use App\Services\BomMasterService;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

(function () use ($app, $user, $httpKernel, $check) {
    $previousUser = auth()->user();
    $previousRequest = app('request');
    DB::beginTransaction();
    try {
        $password = 'Warehouse'.bin2hex(random_bytes(12)).'9';
        $warehouse = User::create(['name' => 'Warehouse access check', 'email' => 'warehouse-access@example.invalid', 'password' => $password, 'is_active' => true]);
        $warehouse->roles()->attach(Role::where('name', 'Warehouse')->firstOrFail());
        $viewer = User::create(['name' => 'Viewer access check', 'email' => 'viewer-access@example.invalid', 'password' => $password, 'is_active' => true]);
        $viewer->roles()->attach(Role::where('name', 'Viewer')->firstOrFail());
        $admin = $user->fresh();
        $cookies = [];
        $http = function ($method, $url, $payload = []) use ($httpKernel, &$cookies) {
            $response = $httpKernel->handle(Request::create($url, $method, $payload, $cookies, [], ['HTTP_ACCEPT' => 'application/json']));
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
        auth()->guard('web')->setUser($admin->fresh());
        foreach (['/', '/a3-report'] as $protectedUrl) {
            $protectedPage = $http('GET', $protectedUrl);
            $check($protectedPage->getStatusCode() === 200
                && $protectedPage->headers->hasCacheControlDirective('no-store')
                && $protectedPage->headers->hasCacheControlDirective('private')
                && $protectedPage->headers->hasCacheControlDirective('must-revalidate')
                && (int) $protectedPage->headers->getCacheControlDirective('max-age') === 0,
                'Authenticated pages must not be stored or reused without checking the session: '.$protectedUrl);
        }
        $managementControls = '//a[contains(@href,"/a3-report/import-out") or contains(@href,"/a3-report/import-schedule-receipt")] | //button[@data-bs-target="#a3HolidayModal"]';
        $check(Role::where('is_system', true)->orderBy('name')->pluck('name')->all() === ['Admin', 'Viewer', 'Warehouse'],
            'The three built-in profiles are Admin, Warehouse and Viewer.');
        foreach (['Admin', 'Warehouse', 'Viewer'] as $name) {
            $expected = Role::systemPermissions($name);
            sort($expected);
            $actual = Role::where('name', $name)->firstOrFail()->permissions()->pluck('name')->sort()->values()->all();
            $check($actual === $expected, $name.' has exactly its defined system permissions.');
        }
        foreach (Permission::LABELS as $permission => $label) {
            $check($admin->hasPermission($permission), 'Admin can use '.$permission.'.');
            $check($viewer->fresh()->hasPermission($permission) === str_ends_with($permission, '.view'),
                'Viewer only receives read permissions: '.$permission.'.');
            $check($warehouse->fresh()->hasPermission($permission) === in_array($permission, ['a3.view', 'a3.manage'], true),
                'Warehouse only receives A3 permissions: '.$permission.'.');
        }
        $adminRole = $admin->roles->firstWhere('name', 'Admin');
        $adminRole->setRelation('permissions', collect());
        $check($admin->hasPermission('a3.manage') && $admin->hasPermission('master.manage'),
            'The active Admin role retains full access independently of stored permission pivots.');

        $importRole = Role::create(['name' => 'Import access check', 'is_system' => false]);
        $importRole->permissions()->sync(Permission::whereIn('name', ['import.view', 'import.manage'])->pluck('id'));
        $importManager = User::create([
            'name' => 'Import access check',
            'email' => 'import-access@example.invalid',
            'password' => $password,
            'is_active' => true,
        ]);
        $importManager->roles()->attach($importRole);
        $batch = function (User $owner, string $filename) {
            return ImportBatch::create([
                'user_id' => $owner->id,
                'type' => 'BOM',
                'mode' => 'master',
                'status' => 'preview',
                'filename' => $filename,
                'file_hash' => hash('sha256', $filename),
                'headers' => [],
                'header_mapping' => [],
                'summary' => [],
            ]);
        };
        $adminBatch = $batch($admin, 'admin-private-bom.xlsx');
        $managerBatch = $batch($importManager, 'manager-private-bom.xlsx');
        auth()->guard('web')->setUser($importManager->fresh());
        $history = $http('GET', '/imports/bom/history');
        $check($history->getStatusCode() === 200 &&
            str_contains($history->getContent(), 'manager-private-bom.xlsx') &&
            ! str_contains($history->getContent(), 'admin-private-bom.xlsx'),
            'Non-admin import history only lists batches owned by the current user.');
        $check($http('GET', route('imports.bom.show', $managerBatch))->getStatusCode() === 200,
            'An import owner can still view their own batch.');
        foreach ([
            ['GET', route('imports.bom.show', $adminBatch)],
            ['GET', route('imports.bom.export', $adminBatch)],
            ['POST', route('imports.bom.commit', $adminBatch), ['confirmed' => 1]],
            ['POST', route('imports.bom.reprocess', $adminBatch)],
        ] as $request) {
            $check($http($request[0], $request[1], $request[2] ?? [])->getStatusCode() === 404,
                'Non-admin users cannot read or modify another user’s import batch.');
        }
        auth()->guard('web')->setUser($admin->fresh());
        $adminHistory = $http('GET', '/imports/bom/history');
        $check($adminHistory->getStatusCode() === 200 &&
            str_contains($adminHistory->getContent(), 'manager-private-bom.xlsx') &&
            str_contains($adminHistory->getContent(), 'admin-private-bom.xlsx') &&
            $http('GET', route('imports.bom.show', $managerBatch))->getStatusCode() === 200,
            'Admin retains cross-user access to import history and batches.');

        auth()->guard('web')->setUser($admin);
        $bom = app(BomManagementService::class)->save(completeBomFixture([
            'part_no_fg_erp' => 'ACCESS-FG', 'part_no_erp' => 'ACCESS-MAT', 'source' => 'IMPORT',
            'part_no_old' => 'ACCESS-OLD', 'category' => 'ACCESS CATEGORY',
        ]), app(BomMasterService::class)->revision());
        $period = PlanningPeriod::firstOrCreate(['month' => '2088-01-01']);
        $reportData = app(A3ReportService::class)->report($period);
        $row = $reportData['rows']->first(fn ($row) => $row['line']->part_no_erp === 'ACCESS-MAT');
        $report = $reportData['report'];
        $check($row !== null, 'A real A3 material is available for permission checks.');

        $primaryWarehouse = Warehouse::where('code', 'UTAMA')->firstOrFail();
        $secondaryWarehouse = Warehouse::create([
            'code' => 'ACCESS-B', 'name' => 'Access Warehouse B', 'is_active' => true,
        ]);
        $warehouse->update(['warehouse_id' => $primaryWarehouse->id]);
        $reportData = app(A3ReportService::class)->report($period);
        $row = $reportData['rows']->first(fn ($item) => $item['line']->part_no_erp === 'ACCESS-MAT');
        $line = $row['line'];
        $check($line->warehouseStocks()->where('warehouse_id', $secondaryWarehouse->id)->value('beginning_stock') === null,
            'A new warehouse requires an explicit Beginning stock when no previous warehouse balance exists.');
        $line->warehouseStocks()->where('warehouse_id', $primaryWarehouse->id)->update(['beginning_stock' => '100']);
        $line->warehouseStocks()->where('warehouse_id', $secondaryWarehouse->id)->update(['beginning_stock' => '50']);
        $line->update(['beginning_stock' => '150']);
        $transferDate = CarbonImmutable::parse('2088-01-01');
        while ($transferDate->isWeekend()) {
            $transferDate = $transferDate->addDay();
        }
        app(A3ReportService::class)->saveTransfer($report->fresh(), [
            'revision' => $report->fresh()->revision,
            'planning_revision' => PlanningState::current()->revision,
            'line_id' => $line->id,
            'date' => $transferDate->format('Y-m-d'),
            'from_warehouse_id' => $primaryWarehouse->id,
            'to_warehouse_id' => $secondaryWarehouse->id,
            'quantity' => '5',
        ]);
        $line->refresh();
        $check(
            $line->warehouseStocks()->where('warehouse_id', $primaryWarehouse->id)->firstOrFail()
                ->actualStockAt($transferDate->format('Y-m-d')) === '95.000000'
            && $line->warehouseStocks()->where('warehouse_id', $secondaryWarehouse->id)->firstOrFail()
                ->actualStockAt($transferDate->format('Y-m-d')) === '55.000000'
            && $line->actualStockAt($transferDate->format('Y-m-d')) === '150.000000',
            'Warehouse transfer moves stock between locations while Final Stock remains unchanged.',
        );

        $readPages = [
            '/', '/sales-orders', '/bom-conversion', '/material-accumulation', '/calculation-import',
            '/bom', '/units', '/categories', '/divisions', '/customers', '/suppliers', '/bom-statuses',
            '/imports/so/history', '/imports/bom/history', '/audit-logs', '/users', '/users/'.$warehouse->id, '/roles',
        ];
        $writePages = ['/bom/create', '/sales-orders/create', '/units/create', '/categories/create',
            '/divisions/create', '/customers/create', '/suppliers/create', '/bom-statuses/create',
            '/imports/so', '/imports/bom', '/calculation-import/input-level', '/users/create', '/roles/create'];
        auth()->guard('web')->setUser($warehouse->fresh());
        $home = $http('GET', '/');
        $check($home->getStatusCode() === 302 && $home->headers->get('Location') === route('a3-report.index'),
            'Warehouse home redirects to A3 instead of a forbidden dashboard.');
        $page = $http('GET', '/a3-report', ['date_from' => '2088-01-01', 'date_to' => '2088-01-31']);
        $check($page->getStatusCode() === 200 && $dom($page)->query('//a[contains(@class,"nav-link")]')->length === 2
            && $dom($page)->query('//a[contains(@class,"nav-link") and normalize-space(.)="A3 Report"]')->length === 1
            && $dom($page)->query('//a[contains(@class,"nav-link") and normalize-space(.)="Dashboard A3"]')->length === 1
            && $dom($page)->query($managementControls)->length === 3
            && $dom($page)->query('//*[@id="a3HolidayModal"]')->length === 1,
            'Warehouse navigation exposes Dashboard A3 and A3 Report with inventory management controls.');
        $scopedPage = $http('GET', '/a3-report', [
            'date_from' => '2088-01-01', 'date_to' => '2088-01-31', 'warehouse' => $secondaryWarehouse->id,
        ]);
        $check($scopedPage->getStatusCode() === 403,
            'Warehouse A is explicitly forbidden from requesting Warehouse B through the A3 URL.');
        $ownPage = $http('GET', '/a3-report', ['warehouse' => $primaryWarehouse->id]);
        $check($ownPage->getStatusCode() === 200,
            'Warehouse A can explicitly request its assigned warehouse.');
        $warehouseB = User::create([
            'name' => 'Warehouse B access check', 'email' => 'warehouse-b-access@example.invalid',
            'password' => $password, 'is_active' => true, 'warehouse_id' => $secondaryWarehouse->id,
        ]);
        $warehouseB->roles()->attach(Role::where('name', 'Warehouse')->firstOrFail());
        auth()->guard('web')->setUser($warehouseB->fresh());
        $check($http('GET', '/a3-report', ['warehouse' => $primaryWarehouse->id])->getStatusCode() === 403,
            'Warehouse B is explicitly forbidden from requesting Warehouse A through the A3 URL.');
        $check($http('GET', '/a3-report', ['warehouse' => $secondaryWarehouse->id])->getStatusCode() === 200,
            'Warehouse B can explicitly request its assigned warehouse.');
        $check($http('GET', '/a3-report')->getStatusCode() === 200,
            'Warehouse B defaults to its assigned warehouse when no warehouse is requested.');
        $warehouseB->update(['warehouse_id' => null]);
        auth()->guard('web')->setUser($warehouseB->fresh());
        $check($http('GET', '/a3-report')->getStatusCode() === 403,
            'A Warehouse account without an assignment is still forbidden.');
        auth()->guard('web')->setUser($admin->fresh());
        foreach ([$primaryWarehouse->id, $secondaryWarehouse->id] as $warehouseId) {
            $check($http('GET', '/a3-report', ['warehouse' => $warehouseId])->getStatusCode() === 200,
                'Admin can still select either warehouse.');
        }
        auth()->guard('web')->setUser($warehouse->fresh());
        try {
            app(A3ReportService::class)->saveTransfer($report->fresh(), [
                'revision' => $report->fresh()->revision,
                'planning_revision' => PlanningState::current()->revision,
                'line_id' => $line->id,
                'date' => $transferDate->format('Y-m-d'),
                'from_warehouse_id' => $secondaryWarehouse->id,
                'to_warehouse_id' => $primaryWarehouse->id,
                'quantity' => '1',
            ]);
            $check(false, 'Warehouse scope must reject transfers from another warehouse.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $check($exception->getStatusCode() === 403,
                'Warehouse scope rejects transfers from another warehouse at the service boundary.');
        }
        foreach (array_slice($readPages, 1) as $url) {
            $check($http('GET', $url)->getStatusCode() === 403, 'Warehouse cannot read another module: '.$url);
        }
        foreach ($writePages as $url) {
            $check($http('GET', $url)->getStatusCode() === 403, 'Warehouse cannot open another module form: '.$url);
        }
        foreach (['/bom/preview', '/sales-orders/preview', '/calculation-import/opening-stock/preview', '/calculation-import/input-level/preview', '/categories', '/users', '/roles'] as $url) {
            $check($http('POST', $url, [])->getStatusCode() === 403, 'Warehouse direct writes outside A3 are forbidden: '.$url);
        }
        foreach (['/a3-report/import-out', '/a3-report/import-out/template',
            '/a3-report/import-schedule-receipt', '/a3-report/import-schedule-receipt/template'] as $url) {
            $check($http('GET', $url)->getStatusCode() === 200, 'Warehouse can open A3 inventory workflows: '.$url);
        }
        foreach (['/a3-report/import-out/preview', '/a3-report/import-schedule-receipt/preview'] as $url) {
            $check($http('POST', $url, [])->getStatusCode() === 422,
                'Warehouse reaches A3 upload validation rather than receiving a permission denial.');
        }
        foreach (['a3-report.out-import.commit', 'a3-report.schedule-import.commit'] as $routeName) {
            $check($http('POST', route($routeName, $bom->import_batch_id), ['confirmed' => 0])->getStatusCode() === 422,
                'Warehouse reaches confirmation validation through the shared request: '.$routeName);
        }
        foreach (['imports.so.commit', 'imports.bom.commit'] as $routeName) {
            $check($http('POST', route($routeName, $bom->import_batch_id), ['confirmed' => 1])->getStatusCode() === 403,
                'The shared commit request does not grant Warehouse access to another import: '.$routeName);
        }
        $settings = $http('POST', route('a3-report.material-settings', $report), [
            'revision' => $report->fresh()->revision, 'planning_revision' => PlanningState::current()->revision,
            'line_id' => $row['line']->id, 'maximum_stock' => '100',
        ]);
        $check($settings->getStatusCode() === 302 && $row['line']->fresh()->maximum_stock === '100.000000',
            'Warehouse can save the permitted maximum-stock setting.');
        $overuseSettings = $http('POST', route('a3-report.material-settings', $report), [
            'revision' => $report->fresh()->revision, 'planning_revision' => PlanningState::current()->revision,
            'line_id' => $row['line']->id, 'address' => '5',
        ]);
        $check($overuseSettings->getStatusCode() === 403, 'Warehouse cannot change the Admin-only overuse tolerance.');
        $daily = $http('POST', route('a3-report.daily-values', $report), [
            'revision' => $report->fresh()->revision, 'planning_revision' => PlanningState::current()->revision,
            'line_id' => $row['line']->id, 'date' => CarbonImmutable::parse('2088-01-01')->nextWeekday()->format('Y-m-d'), 'type' => 'actual_receipt', 'quantity' => '2',
        ]);
        $check($daily->getStatusCode() === 302 && A3DailyValue::where('a3_report_line_id', $row['line']->id)->where('type', 'actual_receipt')->where('quantity', 2)->exists(),
            'Warehouse can save actual A3 stock activity.');

        auth()->guard('web')->setUser($viewer->fresh());
        foreach ($readPages as $url) {
            $response = $http('GET', $url);
            $check($response->getStatusCode() === 200, 'Viewer can read '.$url.'.');
        }
        $page = $http('GET', '/a3-report', ['date_from' => '2088-01-01', 'date_to' => '2088-01-31']);
        $check($page->getStatusCode() === 200 && $dom($page)->query('//*[@data-action] | //form[contains(@action,"a3-report") and @method="POST"]')->length === 0
            && $dom($page)->query($managementControls)->length === 0
            && $dom($page)->query('//*[@id="a3HolidayModal"]')->length === 0,
            'Viewer sees A3 values without editing controls.');
        foreach ($writePages as $url) {
            $check($http('GET', $url)->getStatusCode() === 403, 'Viewer cannot open a write form: '.$url);
        }
        foreach (['/bom/preview', '/sales-orders/preview', '/calculation-import/opening-stock/preview', '/calculation-import/input-level/preview', '/categories', '/users', '/roles',
            '/a3-report/import-out/preview', '/a3-report/import-schedule-receipt/preview',
            route('a3-report.material-settings', $report), route('a3-report.daily-values', $report), route('a3-report.holidays.store', $report)] as $url) {
            $check($http('POST', $url, [])->getStatusCode() === 403, 'Viewer direct business writes are forbidden: '.$url);
        }
        foreach (['/users', '/roles'] as $url) {
            $page = $http('GET', $url);
            $check($dom($page)->query('//a[contains(@href,"/create") or contains(@href,"/edit")]')->length === 0,
                'Viewer administration lists do not expose create/edit actions.');
        }
        $check($http('DELETE', route('bom.destroy', $bom), ['confirmed' => 1])->getStatusCode() === 403,
            'Viewer cannot delete a BOM through a direct request.');

        auth()->guard('web')->setUser($admin->fresh());
        $page = $http('GET', '/a3-report', ['date_from' => '2088-01-01', 'date_to' => '2088-01-31']);
        $check($page->getStatusCode() === 200 && $dom($page)->query($managementControls)->length === 3
            && $dom($page)->query('//*[@id="a3HolidayModal"]')->length === 1,
            'Admin retains both import links and the working holiday modal on A3 Report.');
        foreach (['/users/create', '/roles/create', '/a3-report/import-out', '/a3-report/import-schedule-receipt'] as $url) {
            $check($http('GET', $url)->getStatusCode() === 200, 'Admin retains access to '.$url.'.');
        }
        foreach (['Warehouse', 'Viewer'] as $name) {
            $role = Role::where('name', $name)->firstOrFail();
            $ids = $role->permissions()->pluck('permissions.id')->all();
            $extra = Permission::where('name', 'master.manage')->value('id');
            $check($http('PUT', route('roles.update', $role), ['name' => $name, 'permissions' => [...$ids, $extra]])->getStatusCode() === 422,
                'System '.$name.' permissions cannot be widened through role administration.');
        }
        foreach (Route::getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'a3-report')) {
                $expected = in_array($route->getName(), ['a3-report.index', 'a3-report.export'], true) ? 'can:a3.view' : 'can:a3.manage';
                $check(in_array($expected, $route->gatherMiddleware(), true), 'Every A3 endpoint uses its dedicated permission: '.$route->getName());
            }
        }
        $userCount = User::count();
        app(RolePermissionSeeder::class)->run();
        $check(User::count() === $userCount && $warehouse->fresh()->hasRole('Warehouse') && $viewer->fresh()->hasRole('Viewer'),
            'Repeating role seeding preserves existing accounts and memberships.');
        DB::beginTransaction();
        try {
            $legacy = Role::where('name', 'Warehouse')->firstOrFail();
            $legacy->update(['name' => 'Staff RMC']);
            $legacy->permissions()->sync(Permission::whereIn('name', [
                'dashboard.view', 'master.view', 'master.manage', 'import.view', 'import.manage',
            ])->pluck('id'));
            $check($warehouse->fresh()->hasRole('Staff RMC'), 'The legacy Staff RMC fixture retains its existing account membership.');
            app(RolePermissionSeeder::class)->run();
            $check($warehouse->fresh()->hasRole('Warehouse') && $warehouse->fresh()->hasPermission('a3.manage')
                && ! $warehouse->fresh()->hasPermission('import.manage'), 'Role upgrade migrates legacy Staff RMC to the restricted Warehouse profile.');
        } finally {
            DB::rollBack();
        }

        auth()->guard('web')->logout();
        $login = $http('POST', route('login.store'), ['email' => $warehouse->email, 'password' => $password]);
        $check($login->getStatusCode() === 302 && $login->headers->get('Location') === route('a3-report.index'),
            'Warehouse login lands directly on A3 Report.');
        $warehouse->update(['is_active' => false]);
        auth()->guard('web')->setUser($warehouse->fresh());
        $check($http('GET', '/a3-report')->getStatusCode() === 403, 'Inactive Warehouse users cannot access A3.');
        auth()->guard('web')->logout();
        $check($http('GET', '/a3-report')->getStatusCode() === 401, 'Guests cannot access A3.');
    } finally {
        DB::rollBack();
        $app->instance('request', $previousRequest);
        auth()->guard('web')->setUser($previousUser ?? $user->fresh());
    }
})();
