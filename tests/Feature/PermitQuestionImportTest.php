<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Webkul\Product\Helpers\Indexers\Flat;
use Webkul\Product\Repositories\ProductRepository;
use Webkul\User\Models\Admin;
use Webkul\User\Models\Role;

uses(TestCase::class);

function permitQuestionWorkbook(string $eggSku = 'MAYOR-EGG-DEALER'): UploadedFile
{
    $parts = [
        'Questions' => [
            ['key', 'label', 'help', 'type', 'units', 'minimum', 'maximum', 'precision', 'choices'],
            ['employee_count', 'Employee count', '', 'integer', '', '0', '', '0', ''],
            ['floor_area_m2', 'Floor area', '', 'decimal', 'm²', '0.01', '', '2', ''],
            ['premises_altered', 'Altered premises', '', 'boolean', '', '', '', '', ''],
        ],
        'Question assignments' => [
            ['question', 'target', 'target_key', 'scope', 'required', 'commissioning_category'],
            ['employee_count', 'lgu', '', 'application', 'yes', ''],
            ['floor_area_m2', 'category', 'food-retail', 'application', 'yes', ''],
            ['floor_area_m2', 'sku', 'MAYOR-FRESH-FISH-RETAILER', 'application', 'no', 'food-retail'],
            ['premises_altered', 'sku', $eggSku, 'application', 'yes', 'food-retail'],
        ],
    ];

    $main = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    $relation = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    $package = 'http://schemas.openxmlformats.org/package/2006/relationships';
    $path = tempnam(sys_get_temp_dir(), 'permit-questions-');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    $sheets = $relationships = '';
    foreach (array_keys($parts) as $index => $name) {
        $id = $index + 1;
        $sheets .= '<x:sheet name="'.$name.'" sheetId="'.$id.'" r:id="rId'.$id.'"/>';
        $relationships .= '<Relationship Id="rId'.$id.'" Type="'.$relation.'/worksheet" Target="worksheets/sheet'.$id.'.xml"/>';
        $rows = '';
        foreach ($parts[$name] as $rowIndex => $values) {
            $number = $rowIndex + 1;
            $rows .= '<x:row r="'.$number.'">';
            foreach ($values as $column => $value) {
                if ($value !== '') {
                    $rows .= '<x:c r="'.chr(65 + $column).$number.'" t="inlineStr"><x:is><x:t>'.htmlspecialchars($value, ENT_XML1).'</x:t></x:is></x:c>';
                }
            }
            $rows .= '</x:row>';
        }
        $zip->addFromString('xl/worksheets/sheet'.$id.'.xml', '<x:worksheet xmlns:x="'.$main.'"><x:sheetData>'.$rows.'</x:sheetData></x:worksheet>');
    }
    $zip->addFromString('xl/workbook.xml', '<x:workbook xmlns:x="'.$main.'" xmlns:r="'.$relation.'"><x:sheets>'.$sheets.'</x:sheets></x:workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<Relationships xmlns="'.$package.'">'.$relationships.'</Relationships>');
    $zip->addFromString('[Content_Types].xml', '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/></Types>');
    $zip->close();
    $bytes = file_get_contents($path);
    unlink($path);

    return UploadedFile::fake()->createWithContent('permit-questions.xlsx', $bytes);
}

test('commissioning previews workbook question inheritance against both real catalogue SKUs', function () {
    $csv = fopen(__DIR__.'/../Fixtures/lob-catalogue.csv', 'r');
    $columns = fgetcsv($csv, escape: '');
    $products = app(ProductRepository::class);
    while (($values = fgetcsv($csv, escape: '')) !== false) {
        $row = array_combine($columns, $values);
        $product = $products->create(['sku' => $row['sku'], 'type' => $row['type'],
            'attribute_family_id' => DB::table('attribute_families')->where('code', $row['attribute_family_code'])->value('id')]);
        $products->update($row, $product->id, ['name', 'status', 'visible_individually', 'price', 'url_key']);
        $product->channels()->syncWithoutDetaching([core()->getCurrentChannel()->id]);
        app(Flat::class)->refresh($product->fresh());
    }
    fclose($csv);

    $route = route('admin.permit-commissioning.questions.preview');
    $limited = Role::factory()->create(['permission_type' => 'custom', 'permissions' => ['business-permits']]);
    $this->actingAs(Admin::factory()->create(['role_id' => $limited->id, 'status' => true]), 'admin')
        ->post($route, ['workbook' => permitQuestionWorkbook()])->assertStatus(401);

    $this->actingAs(Admin::factory()->create(['status' => true]), 'admin');
    $this->get(route('admin.permit-commissioning.questions.show'))->assertOk()->assertSee('Preview question workbook');
    $example = UploadedFile::fake()->createWithContent(
        'permit-question-catalogue-example.xlsx',
        file_get_contents(resource_path('catalog/permit-question-catalogue-example.xlsx')),
    );
    $response = $this->post($route, ['workbook' => $example])->assertOk()
        ->assertSee('Fresh Fish Retailer')->assertSee('Egg Dealer')->assertSee('Once per application');
    $result = $response->viewData('results');
    expect($result['MAYOR-FRESH-FISH-RETAILER']['questions']['floor_area_m2'])
        ->toMatchArray(['scope' => 'application', 'required' => false, 'source' => 'sku'])
        ->and($result['MAYOR-EGG-DEALER']['questions']['floor_area_m2'])
        ->toMatchArray(['scope' => 'application', 'required' => true, 'source' => 'category'])
        ->and($result['MAYOR-EGG-DEALER']['questions']['employee_count']['minimum'])->toBe('0');

    $this->post($route, ['workbook' => permitQuestionWorkbook('MAYOR-MISSING')])->assertSessionHasErrors('workbook');

    app('view.finder')->prependNamespace('shop', resource_path('themes/default/views'));
    $this->withoutVite();
    config(['responsecache.enabled' => false]);
    $freshFish = '/mayor-fresh-fish-retailer';
    $egg = '/mayor-egg-dealer';
    $this->get($freshFish)->assertOk()->assertDontSee('Application questions');
    $this->post($route, ['workbook' => $example, 'intent' => 'draft', 'name' => 'Two-SKU questions'])->assertRedirect();
    $revision = DB::table('permit_question_revisions')->where('name', 'Two-SKU questions')->first();
    $name = 'admin.permit-commissioning.questions.';
    $this->post(route($name.'select', $revision->id))->assertSessionHasErrors('revision');
    $this->post(route($name.'publish', $revision->id), ['reviewed' => 1])->assertSessionHasErrors('revision');
    $this->get(route($name.'review', $revision->id))->assertOk()->assertSee('Publish question revision');
    $this->post(route($name.'publish', $revision->id), ['reviewed' => 1])->assertRedirect(route($name.'review', $revision->id));

    $this->get($freshFish)->assertOk()->assertDontSee('Application questions');
    $this->post(route($name.'select', $revision->id))->assertRedirect(route($name.'review', $revision->id));
    $this->get($freshFish)->assertOk()->assertSee('Employee count')->assertSee('Business floor area')
        ->assertSee('Optional')->assertDontSee('Premises altered');
    $this->get($egg)->assertOk()->assertSee('Employee count')->assertSee('Business floor area')
        ->assertSee('Premises altered')->assertDontSee('Optional');
    expect(app(\App\Domain\BusinessPermits\PermitQuestionRevisions::class)->forSku('MAYOR-UNCONFIGURED'))->toBe([]);

    $this->get($freshFish)->assertSee('name="answers[employee_count]"', false)->assertSee('Continue application');
    $this->get($egg)->assertSee('name="answers[premises_altered]"', false);

    auth()->shouldUse('customer');
    $customer = \Webkul\Customer\Models\Customer::factory()->create([
        'channel_id' => core()->getCurrentChannel()->id,
        'password' => \Illuminate\Support\Facades\Hash::make('TestPass123!'),
    ]);
    $configure = route('business-permits.configure');
    $mine = route('business-permits.index');
    $payload = ['sku' => 'MAYOR-EGG-DEALER', 'revision' => $revision->id,
        'answers' => ['employee_count' => '0', 'floor_area_m2' => '25.50', 'premises_altered' => 'no']];
    $invalid = $payload;
    unset($invalid['answers']['premises_altered']);
    $this->post($configure, $invalid)->assertSessionHasErrors('answers.premises_altered');
    $this->post($configure, array_replace($payload, ['revision' => $revision->id + 1]))->assertSessionHasErrors('revision');
    $this->post($configure, $payload)->assertRedirect(route('shop.customer.session.index'));
    $pending = session(\App\Domain\BusinessPermits\PermitQuestionIntake::SESSION_KEY);
    $this->assertDatabaseMissing('business_permit_applications', ['customer_id' => $customer->id]);
    $this->post(route('shop.customer.session.create'), ['email' => $customer->email, 'password' => 'TestPass123!'])
        ->assertRedirect($mine);
    $this->get($mine)->assertOk()->assertSee('Egg Dealer');
    $this->withSession([\App\Domain\BusinessPermits\PermitQuestionIntake::SESSION_KEY => $pending])
        ->get($mine)->assertOk();
    $applications = \App\Domain\BusinessPermits\BusinessPermitApplication::where('customer_id', $customer->id)->get();
    expect($applications)->toHaveCount(1);
    $draft = $applications->sole();
    expect($draft->question_answers)->toEqual($payload['answers'])
        ->and((int) $draft->question_revision_id)->toBe((int) $revision->id)
        ->and($draft->status->value)->toBe('draft');
    $this->get(route('business-permits.edit', $draft))->assertOk()->assertSee('Saved application answers')
        ->assertSee('25.50')->assertSee('0 employees');

    $other = \Webkul\Customer\Models\Customer::factory()->create();
    $this->actingAs($other, 'customer')->get(route('business-permits.edit', $draft))->assertNotFound();
    $this->post($configure, [
        'sku' => 'MAYOR-FRESH-FISH-RETAILER', 'revision' => $revision->id,
        'answers' => ['employee_count' => '0', 'floor_area_m2' => ''],
    ])->assertRedirect($mine);
    $this->get($mine)->assertOk()->assertSee('Fresh Fish Retailer')->assertDontSee('Egg Dealer');
    expect(\App\Domain\BusinessPermits\BusinessPermitApplication::where('customer_id', $other->id)->sole()->question_answers)
        ->toEqual(['employee_count' => '0', 'floor_area_m2' => null]);

    $this->actingAs($customer, 'customer');
    $review = route('business-permits.review', $draft);
    $submit = route('business-permits.submit', $draft);
    $this->get($review)->assertRedirect(route('business-permits.edit', $draft))->assertSessionHasErrors('business_name');
    $this->post($submit)->assertSessionHasErrors('business_name');
    $draft->update([
        'business_name' => 'Signed Test Shop', 'owner_name' => 'Applicant',
        'business_address' => 'Market Street', 'nature_of_business' => 'Egg retail', 'contact_number' => '09171234567',
    ]);
    $draft->forceFill(['question_answers' => ['floor_area_m2' => '25.50', 'premises_altered' => 'no']])->save();
    $this->get($review)->assertSessionHasErrors('answers.employee_count');
    $this->post($submit)->assertSessionHasErrors('answers.employee_count');
    $draft->forceFill(['question_answers' => $payload['answers']])->save();
    $page = $this->get($review)->assertOk()->assertSee('Application for Business Permit')
        ->assertSee('0 employees')->assertSee('25.50')->assertSee('Signature pad');
    $token = $page->viewData('reviewToken');
    $signed = ['review_token' => $token, 'undertaking' => '1'];
    $this->post($submit, $signed)->assertSessionHasErrors('signature');
    $image = imagecreatetruecolor(600, 200);
    imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
    imageline($image, 10, 20, 200, 50, imagecolorallocate($image, 0, 0, 0));
    ob_start();
    imagepng($image);
    $signed['signature'] = 'data:image/png;base64,'.base64_encode(ob_get_clean());
    $draft->update(['business_address' => 'Updated Market Street']);
    $this->post($submit, $signed)->assertSessionHasErrors('signature');
    $this->assertDatabaseMissing('permit_declarations', ['application_id' => $draft->id]);
    $signed['review_token'] = $this->get($review)->assertOk()->viewData('reviewToken');
    $this->post($submit, $signed)->assertSessionHasNoErrors()->assertRedirect();
    $record = DB::table('permit_declarations')->where('application_id', $draft->id)->sole();
    $declaration = json_decode($record->declaration, true, flags: JSON_THROW_ON_ERROR);
    expect($declaration['details']['business_address'])->toBe('Updated Market Street')
        ->and($declaration['answers']['employee_count'])->toBe('0')
        ->and($draft->fresh()->status->value)->not->toBe('draft');

    // The register, published questions and charge products suffice for a new application.
    DB::table('product_flat')->whereIn('sku', ['MAYOR-EGG-DEALER', 'MAYOR-FRESH-FISH-RETAILER'])
        ->update(['visible_individually' => 0]);
    foreach (['TEST-PERMIT-FEE', 'TEST-PREMISES-FEE'] as $sku) {
        \Webkul\Product\Models\Product::firstOrCreate(['sku' => $sku], ['type' => 'virtual', 'attribute_family_id' => 1]);
    }
    $rules = \Symfony\Component\Yaml\Yaml::parseFile(__DIR__.'/../Fixtures/lob-fees.yaml');
    $rules['default']['components'] = [
        'premises' => ['label' => 'Shared premises fee', 'office' => 'treasury', 'outcome' => 'fixed',
            'minor' => 100, 'scope' => 'per_premises', 'product_sku' => 'TEST-PREMISES-FEE'],
    ];
    $rules['categories']['food-retail']['components']['mayors-permit']['product_sku'] = 'TEST-PERMIT-FEE';
    $rules['categories']['food-retail']['components']['mayors-permit']['minor'] = 200;
    $fees = app(\App\Domain\BusinessPermits\FixedBusinessFees::class);
    $actor = Admin::factory()->create();
    $fees->selectRevision($fees->publish('classification-register-test', $rules, $actor->id));

    $activities = ['MAYOR-EGG-DEALER', 'MAYOR-FRESH-FISH-RETAILER'];
    $entry = route('business-permits.start');
    $this->get($entry)->assertOk()->assertSee('New Business Permit')->assertSee('Egg Dealer')->assertSee('Fresh Fish Retailer');
    $this->get(route('business-permits.start', ['classifications' => ['UNKNOWN']]))
        ->assertRedirect($entry)->assertSessionHasErrors();
    $questionsPage = route('business-permits.start', ['classifications' => $activities]);
    $questions = $this->get($questionsPage)->assertOk()->viewData('questions');
    expect(array_keys($questions))->toContain('floor_area_m2')
        ->not->toContain('MAYOR-EGG-DEALER_floor_area_m2', 'MAYOR-FRESH-FISH-RETAILER_floor_area_m2');
    expect($questions['floor_area_m2']['required'])->toBeTrue();
    $answers = [];
    foreach ($questions as $key => $question) {
        $answers[$key] = match ($question['type']) {
            'integer' => '0',
            'decimal' => '25.50',
            'boolean' => 'no',
        };
    }
    $setup = ['classifications' => $activities, 'answers' => $answers, 'revision' => $revision->id];
    $this->from($questionsPage)->post(route('business-permits.start.store'), array_replace($setup, [
        'answers' => array_diff_key($answers, ['floor_area_m2' => true]),
    ]))->assertSessionHasErrors('answers.floor_area_m2');
    $this->post(route('business-permits.start.store'), $setup)->assertRedirect($mine);
    $this->get($mine)->assertOk();
    $registered = \App\Domain\BusinessPermits\BusinessPermitApplication::where('customer_id', $customer->id)->latest('id')->firstOrFail();
    expect(array_keys($registered->classification_selection))->toBe($activities);
    DB::table('permit_classifications')->where('code', 'MAYOR-FRESH-FISH-RETAILER')
        ->update(['name' => 'Renamed fish classification', 'retired_at' => now()]);
    $this->get($entry)->assertOk()->assertDontSee('Renamed fish classification');
    $this->get($questionsPage)->assertRedirect($entry)->assertSessionHasErrors();

    $registered->update($draft->only(array_keys(\App\Domain\BusinessPermits\PermitDeclaration::DETAILS)));
    $registeredReview = $this->get(route('business-permits.review', $registered))->assertOk()
        ->assertSee('Egg Dealer')->assertSee('Fresh Fish Retailer');
    $this->post(route('business-permits.submit', $registered), array_replace($signed, [
        'review_token' => $registeredReview->viewData('reviewToken'),
    ]))->assertSessionHasNoErrors()->assertRedirect();
    $pin = app(\App\Domain\BusinessPermits\PermitRulePin::class)->find($registered->id);
    expect($pin['businesses'])->toBe($activities)
        ->and(array_column($pin['fixed_business_lines'], 'product_sku'))->toBe(['TEST-PREMISES-FEE', 'TEST-PERMIT-FEE', 'TEST-PERMIT-FEE'])
        ->and(array_column($pin['fixed_business_lines'], 'amount'))->toBe(['1.00', '2.00', '2.00']);
    $workflow = app(\App\Domain\BusinessPermits\ApplicationWorkflow::class);
    $workflow->review($registered->id, \App\Domain\BusinessPermits\ApplicationStatus::UnderReview, $actor->id, $actor->name, null);
    $workflow->review($registered->id, \App\Domain\BusinessPermits\ApplicationStatus::Reviewed, $actor->id, $actor->name, null);
    $assessment = app(\App\Domain\BusinessPermits\AssessmentWorkflow::class)->start($registered->id, $actor->id, $actor->name);
    $charges = DB::table('business_permit_assessment_lines')->where('assessment_id', $assessment)->orderBy('id')->get();
    expect($charges->pluck('amount')->all())->toBe(['1.00', '2.00', '2.00'])
        ->and($charges->pluck('description')->all())->toBe([
            'Shared premises fee', 'Mayor’s Permit fee · Egg Dealer', 'Mayor’s Permit fee · Fresh Fish Retailer',
        ]);
    expect($draft->fresh()->classification_selection)->toBeNull()
        ->and(DB::table('permit_declarations')->where('application_id', $draft->id)->value('fingerprint'))->toBe($record->fingerprint);

});
