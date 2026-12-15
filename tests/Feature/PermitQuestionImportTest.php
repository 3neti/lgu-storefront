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

});
