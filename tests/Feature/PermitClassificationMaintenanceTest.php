<?php

use App\Domain\BusinessPermits\PermitClassifications;
use App\Domain\BusinessPermits\PilotActivation;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;
use Webkul\User\Models\Admin;
use Webkul\User\Models\Role;

uses(TestCase::class);

function classificationWorkbook(array $rows): UploadedFile
{
    $book = new Spreadsheet;
    $book->getActiveSheet()->setTitle('Lines of Business')->fromArray([['code', 'name', 'status'], ...$rows]);
    $path = tempnam(sys_get_temp_dir(), 'permit-classifications-');
    try {
        (new Xlsx($book))->save($path);

        return UploadedFile::fake()->createWithContent('classifications.xlsx', file_get_contents($path));
    } finally {
        unlink($path);
    }
}

test('commissioning staff maintain stable classification codes and import only reviewed workbook changes', function () {
    $prefix = 'admin.permit-classifications.';
    $admin = Admin::factory()->create(['status' => true]);
    $role = Role::factory()->create(['permission_type' => 'custom', 'permissions' => ['business-permits']]);
    $limited = Admin::factory()->create(['role_id' => $role->id, 'status' => true]);
    $this->actingAs($limited, 'admin')->get(route($prefix.'index'))->assertStatus(401);
    $this->post(route($prefix.'import'), ['token' => str_repeat('x', 64)])->assertStatus(401);

    $pilot = app(PilotActivation::class)->current()?->id;
    $code = 'TEST-CLASSIFICATION';
    $newCode = 'TEST-WORKBOOK-CLASSIFICATION';
    $this->actingAs($admin, 'admin')->get(route($prefix.'index'))->assertOk()->assertSee('Lines of Business');
    $this->get(route($prefix.'template'))->assertDownload('lines-of-business-template.xlsx');
    $this->post(route($prefix.'store'), ['code' => $code, 'name' => 'Created label'])->assertRedirect();
    $this->post(route($prefix.'store'), ['code' => $code, 'name' => 'Duplicate'])->assertSessionHasErrors('code');
    $this->put(route($prefix.'update', $code), ['code' => 'UNUSED-CHANGE', 'name' => 'Edited label'])->assertRedirect();
    $this->assertDatabaseMissing('permit_classifications', ['code' => 'UNUSED-CHANGE']);
    $this->assertDatabaseHas('permit_classifications', ['code' => $code, 'name' => 'Edited label', 'retired_at' => null]);

    $preview = route($prefix.'preview');
    $apply = route($prefix.'import');
    $rows = [[$code, 'Edited label', 'retired'], [$newCode, 'Imported label', 'active']];
    $this->post($preview, ['workbook' => classificationWorkbook([$rows[0], $rows[0]])])->assertSessionHasErrors('workbook');
    $review = $this->post($preview, ['workbook' => classificationWorkbook($rows)])
        ->assertOk()->assertSee('Review proposed changes')->assertSee('Imported label');
    expect(array_column($review->viewData('review'), 'action'))->toBe(['Retire', 'Create']);
    $this->assertDatabaseMissing('permit_classifications', ['code' => $newCode]);
    $this->assertDatabaseHas('permit_classifications', ['code' => $code, 'retired_at' => null]);
    $this->put(route($prefix.'update', $code), ['name' => 'Changed after preview'])->assertRedirect();
    $this->post($apply, ['token' => $review->viewData('token')])->assertSessionHasErrors('workbook');
    $this->assertDatabaseMissing('permit_classifications', ['code' => $newCode]);

    $review = $this->post($preview, ['workbook' => classificationWorkbook($rows)])->assertOk();
    $this->post($apply, ['token' => $review->viewData('token')])->assertRedirect(route($prefix.'index'));
    $this->post($apply, ['token' => $review->viewData('token')])->assertSessionHasErrors('workbook');
    expect(app(PermitClassifications::class)->names(activeOnly: true))->not->toHaveKey($code);
    $this->assertDatabaseHas('permit_classifications', ['code' => $newCode, 'name' => 'Imported label', 'retired_at' => null]);
    $this->post(route($prefix.'retire', $newCode))->assertRedirect();
    expect(app(PermitClassifications::class)->retired($newCode))->toBeTrue()
        ->and(app(PilotActivation::class)->current()?->id)->toBe($pilot);
});
