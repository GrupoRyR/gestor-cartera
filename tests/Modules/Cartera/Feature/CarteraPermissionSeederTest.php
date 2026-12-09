<?php

use App\Modules\Cartera\Database\Seeders\CarteraPermissionSeeder;
use App\Modules\Core\Contracts\Enums\Role;
use App\Modules\Core\Database\Seeders\CorePermissionSeeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role as SpatieRole;

dataset('cartera permissions', ['cartera.view', 'cartera.manage', 'cartera.export']);

it('gives every Cartera permission to the portfolio manager, the analyst and the superadmin only', function (string $permission) {
    // Core runs first in DatabaseSeeder and creates every role.
    $this->seed(CorePermissionSeeder::class);
    $this->seed(CarteraPermissionSeeder::class);

    foreach (Role::cases() as $role) {
        expect(SpatieRole::findByName($role->value, 'web')->hasPermissionTo($permission))
            ->toBe(in_array($role, [Role::PortfolioManager, Role::PortfolioAnalyst, Role::SuperAdmin], true), "{$role->value} / {$permission}");
    }
})->with('cartera permissions');

it('lets only the analyst and the manager write commitments, like the Core service in SDC', function () {
    $this->seed(CorePermissionSeeder::class);
    $this->seed(CarteraPermissionSeeder::class);

    foreach (Role::cases() as $role) {
        expect(SpatieRole::findByName($role->value, 'web')->hasPermissionTo('cartera.commitments.write'))
            ->toBe(in_array($role, [Role::PortfolioManager, Role::PortfolioAnalyst], true), $role->value);
    }
});

it('lets only the analyst and the manager change the status of any commitment', function () {
    $this->seed(CorePermissionSeeder::class);
    $this->seed(CarteraPermissionSeeder::class);

    foreach (Role::cases() as $role) {
        expect(SpatieRole::findByName($role->value, 'web')->hasPermissionTo('cartera.commitments.status'))
            ->toBe(in_array($role, [Role::PortfolioManager, Role::PortfolioAnalyst], true), $role->value);
    }
});

it('opens the client list on «Mi cartera» only for the analyst', function () {
    $this->seed(CorePermissionSeeder::class);
    $this->seed(CarteraPermissionSeeder::class);

    foreach (Role::cases() as $role) {
        expect(SpatieRole::findByName($role->value, 'web')->hasPermissionTo('cartera.clients.start_on_mine'))
            ->toBe($role === Role::PortfolioAnalyst, $role->value);
    }
});

it('can be seeded twice without duplicating anything', function () {
    $this->seed(CarteraPermissionSeeder::class);
    $this->seed(CarteraPermissionSeeder::class);

    expect(Permission::query()->where('name', 'like', 'cartera.%')->count())->toBe(6);
});
