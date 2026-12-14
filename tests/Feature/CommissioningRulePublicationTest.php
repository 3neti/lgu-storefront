<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;
use Webkul\User\Models\Admin;
use Webkul\User\Models\Role;

uses(TestCase::class);

test('municipal fee rule revisions require review and are published exactly once', function () {
    $municipality = 'rules-'.Str::lower((string) Str::ulid());
    $role = Role::factory()->create(['permission_type' => 'all']);
    $admin = Admin::factory()->create(['role_id' => $role->id, 'status' => true]);
    $this->actingAs($admin, 'admin');
    $this->post(route('admin.permit-commissioning.rules.publish'), ['token' => str_repeat('0', 64)])->assertSessionHasErrors('rules');
    foreach (['treasury', 'engineering'] as $office) {
        DB::table('permit_offices')->insert(['municipality_key' => $municipality, 'code' => $office, 'name' => ucfirst($office)]);
    }
    $draft = config('permit-rule-preview');
    $draft['default']['authority'] = 'Synthetic commissioning approval';
    $rules = json_encode($draft, JSON_THROW_ON_ERROR);
    $rows = DB::table('permit_rule_revisions')->where('municipality_key', $municipality);
    $this->post(route('admin.permit-commissioning.rules.review'), ['municipality' => $municipality, 'rules' => '{'])->assertSessionHasErrors('rules');
    for ($attempt = 0; $attempt < 2; $attempt++) {
        $review = $this->post(route('admin.permit-commissioning.rules.review'), compact('municipality', 'rules'));
        $review->assertOk()->assertSee('Site visit')->assertSee('₱12.34');
        expect($rows->count())->toBe($attempt);
        $this->post(route('admin.permit-commissioning.rules.publish'), ['token' => $review->viewData('token')])->assertRedirect();
    }
    expect($rows->count())->toBe(1)
        ->and($rows->value('fingerprint'))->toBe(hash('sha256', $rules));
});
