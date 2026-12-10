<?php

namespace Tests\Feature;

use App\Models\ExcelImport;
use App\Models\SuperAdmin;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class ExcelImportRowsTest extends TestCase
{
    use RefreshDatabase;

    private function createImport(): ExcelImport
    {
        Schema::dropIfExists('business');
        Schema::create('business', function (Blueprint $table) {
            $table->id();
            $table->text('excel_id')->nullable();
            $table->text('name')->nullable();
            $table->text('owner')->nullable();
            $table->text('unconfigured')->nullable();
            $table->timestamps();
        });
        $import = ExcelImport::create([
            'original_filename' => 'business.xlsx',
            'table_name' => 'business',
            'columns' => ['excel_id', 'name', 'owner', 'unconfigured'],
            'row_count' => 0,
        ]);
        foreach (['id' => 'Integer', 'Name' => 'Text', 'Owner' => 'Reference'] as $field => $type) {
            $import->configs()->create([
                'table_name' => 'business',
                'unique_field_name' => $field,
                'data_type' => $type,
                'mandatory' => $field === 'Name' ? 'Yes' : 'No',
            ]);
        }

        return $import;
    }

    #[TestWith(['Business'])]
    #[TestWith(['Group 1'])]
    #[TestWith(['Transaction 123'])]
    public function test_creates_a_row_using_the_import_config(string $name): void
    {
        $import = $this->createImport();
        Sanctum::actingAs(new SuperAdmin);

        $this->postJson("/api/super-admin/excel/imports/{$import->id}/rows", ['excel_id' => 42, 'name' => $name])
            ->assertCreated()->assertJsonPath('data.name', $name);

        $this->assertDatabaseHas('business', ['excel_id' => '42', 'name' => $name, 'owner' => null]);
        $this->assertSame(1, $import->fresh()->row_count);
    }

    public function test_partial_update_preserves_other_fields_and_count(): void
    {
        $import = $this->createImport();
        $rowId = DB::table('business')->insertGetId(['excel_id' => '42', 'name' => 'Before', 'owner' => 'Existing']);
        $import->update(['row_count' => 1]);
        Sanctum::actingAs(new SuperAdmin);

        $this->patchJson("/api/super-admin/excel/imports/{$import->id}/rows/{$rowId}", ['name' => 'After'])
            ->assertOk()->assertJsonPath('data.name', 'After');

        $this->assertDatabaseHas('business', ['id' => $rowId, 'excel_id' => '42', 'name' => 'After', 'owner' => 'Existing']);
        $this->assertSame(1, $import->fresh()->row_count);
    }

    #[TestWith(['excel_id', 'abc'])]
    #[TestWith(['excel_id', 1.5])]
    #[TestWith(['name', 123])]
    #[TestWith(['owner', 'Reference'])]
    #[TestWith(['owner', null])]
    #[TestWith(['unconfigured', 'Value'])]
    #[TestWith(['id', 99])]
    #[TestWith(['created_at', '2020-01-01'])]
    public function test_returns_422_for_invalid_or_unsupported_fields(string $field, mixed $value): void
    {
        $import = $this->createImport();
        Sanctum::actingAs(new SuperAdmin);

        $this->postJson("/api/super-admin/excel/imports/{$import->id}/rows", [$field => $value] + ['name' => 'Business'])
            ->assertUnprocessable()->assertJsonValidationErrors($field);

        $this->assertDatabaseCount('business', 0);
        $this->assertSame(0, $import->fresh()->row_count);
    }

    public function test_returns_422_for_missing_mandatory_text(): void
    {
        $import = $this->createImport();
        Sanctum::actingAs(new SuperAdmin);

        $this->postJson("/api/super-admin/excel/imports/{$import->id}/rows", ['excel_id' => 42])
            ->assertUnprocessable()->assertJsonValidationErrors('name');

        $this->assertDatabaseCount('business', 0);
    }

    #[TestWith(['1'])]
    #[TestWith(['001'])]
    #[TestWith(['-12'])]
    #[TestWith(['1.5'])]
    #[TestWith([' 123 '])]
    #[TestWith(['1e3'])]
    public function test_numeric_only_text_returns_422_for_adding_and_editing(string $value): void
    {
        $import = $this->createImport();
        $rowId = DB::table('business')->insertGetId(['name' => 'Original']);
        $import->update(['row_count' => 1]);
        Sanctum::actingAs(new SuperAdmin);

        $message = 'The name field must contain text, not only a number.';
        $this->postJson("/api/super-admin/excel/imports/{$import->id}/rows", ['name' => $value])
            ->assertUnprocessable()->assertJsonValidationErrors(['name' => $message]);
        $this->patchJson("/api/super-admin/excel/imports/{$import->id}/rows/{$rowId}", ['name' => $value])
            ->assertUnprocessable()->assertJsonValidationErrors(['name' => $message]);

        $this->assertDatabaseCount('business', 1);
        $this->assertDatabaseHas('business', ['id' => $rowId, 'name' => 'Original']);
        $this->assertSame(1, $import->fresh()->row_count);
    }

    public function test_invalid_update_does_not_change_the_row(): void
    {
        $import = $this->createImport();
        $rowId = DB::table('business')->insertGetId(['name' => 'Before']);
        Sanctum::actingAs(new SuperAdmin);

        $this->patchJson("/api/super-admin/excel/imports/{$import->id}/rows/{$rowId}", ['name' => ['invalid']])
            ->assertUnprocessable()->assertJsonValidationErrors('name');

        $this->assertDatabaseHas('business', ['id' => $rowId, 'name' => 'Before']);
    }

    public function test_missing_row_and_import_return_404(): void
    {
        $import = $this->createImport();
        Sanctum::actingAs(new SuperAdmin);

        $this->patchJson("/api/super-admin/excel/imports/{$import->id}/rows/999", ['name' => 'After'])->assertNotFound();
        $this->postJson('/api/super-admin/excel/imports/999/rows', ['name' => 'Business'])->assertNotFound();
        Schema::drop('business');
        $this->postJson("/api/super-admin/excel/imports/{$import->id}/rows", ['name' => 'Business'])->assertNotFound();
    }

    #[TestWith(['50', 'Group 1'])]
    #[TestWith(['7', 'Group 1'])]
    #[TestWith(['G or T', 'G'])]
    #[TestWith(['G or T', 'T'])]
    #[TestWith(['Business', 'Business'])]
    public function test_accepts_text_matching_its_spec(string $spec, string $value): void
    {
        $import = $this->createImport();
        $import->configs()->where('unique_field_name', 'Name')->update(['spec' => $spec]);
        Sanctum::actingAs(new SuperAdmin);

        $this->postJson("/api/super-admin/excel/imports/{$import->id}/rows", ['name' => $value])
            ->assertCreated()->assertJsonPath('data.name', $value);

        $this->assertDatabaseHas('business', ['name' => $value]);
    }

    #[TestWith(['5', 'Group 1'])]
    #[TestWith(['G or T', 'Group'])]
    #[TestWith(['G or T', 'g'])]
    #[TestWith(['Business', 'Other'])]
    public function test_rejects_text_outside_its_spec_on_create_and_update(string $spec, string $value): void
    {
        $import = $this->createImport();
        $import->configs()->where('unique_field_name', 'Name')->update(['spec' => $spec]);
        $rowId = DB::table('business')->insertGetId(['name' => 'Original']);
        Sanctum::actingAs(new SuperAdmin);

        $this->postJson("/api/super-admin/excel/imports/{$import->id}/rows", ['name' => $value])
            ->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->patchJson("/api/super-admin/excel/imports/{$import->id}/rows/{$rowId}", ['name' => $value])
            ->assertUnprocessable()->assertJsonValidationErrors('name');

        $this->assertDatabaseCount('business', 1);
        $this->assertDatabaseHas('business', ['id' => $rowId, 'name' => 'Original']);
    }

    public function test_skips_reference_specs_on_create_and_update_but_checks_data_type(): void
    {
        $import = $this->createImport();
        $import->configs()->where('unique_field_name', 'Name')->update([
            'spec' => "[City].[Name] WHERE [City].[Group Or Transaction]='T'",
        ]);
        Sanctum::actingAs(new SuperAdmin);

        $response = $this->postJson("/api/super-admin/excel/imports/{$import->id}/rows", ['name' => 'Any City'])
            ->assertCreated();
        $rowId = $response->json('data.id');
        $this->patchJson("/api/super-admin/excel/imports/{$import->id}/rows/{$rowId}", ['name' => 'Another City'])
            ->assertOk();
        $this->patchJson("/api/super-admin/excel/imports/{$import->id}/rows/{$rowId}", ['name' => 123])
            ->assertUnprocessable()->assertJsonValidationErrors('name');

        $this->assertDatabaseHas('business', ['id' => $rowId, 'name' => 'Another City']);
    }

    public function test_validates_data_type_before_spec(): void
    {
        $import = $this->createImport();
        $import->configs()->where('unique_field_name', 'Name')->update(['spec' => 'G or T']);
        Sanctum::actingAs(new SuperAdmin);

        $this->postJson("/api/super-admin/excel/imports/{$import->id}/rows", ['name' => 1])
            ->assertUnprocessable()->assertJsonPath('errors.name', ['The name field must be a string.']);

        $this->assertDatabaseCount('business', 0);
    }

    public function test_generates_integer_system_values_after_existing_imported_values(): void
    {
        $import = $this->createImport();
        $import->configs()->where('unique_field_name', 'id')->update(['spec' => 'Unique Internal System Name Value', 'mandatory' => 'Yes']);
        DB::table('business')->insert([
            ['excel_id' => '9', 'name' => 'First'],
            ['excel_id' => '10', 'name' => 'Second'],
        ]);
        Sanctum::actingAs(new SuperAdmin);

        $first = $this->postJson("/api/super-admin/excel/imports/{$import->id}/rows", ['name' => 'New'])
            ->assertCreated()->assertJsonPath('data.excel_id', '11');
        $this->postJson("/api/super-admin/excel/imports/{$import->id}/rows", ['name' => 'Another'])
            ->assertCreated()->assertJsonPath('data.excel_id', '12');
        $rowId = $first->json('data.id');
        $this->patchJson("/api/super-admin/excel/imports/{$import->id}/rows/{$rowId}", ['name' => 'Updated'])
            ->assertOk()->assertJsonPath('data.excel_id', '11');
        $this->patchJson("/api/super-admin/excel/imports/{$import->id}/rows/{$rowId}", ['excel_id' => 99])
            ->assertUnprocessable()->assertJsonValidationErrors('excel_id');
        $this->postJson("/api/super-admin/excel/imports/{$import->id}/rows", ['excel_id' => 99, 'name' => 'Manual'])
            ->assertUnprocessable()->assertJsonValidationErrors('excel_id');

        $this->assertDatabaseHas('business', ['id' => $rowId, 'excel_id' => '11', 'name' => 'Updated']);
        $this->assertDatabaseCount('business', 4);
    }

    public function test_generates_unique_text_system_values(): void
    {
        $import = $this->createImport();
        $import->configs()->where('unique_field_name', 'id')->update([
            'data_type' => 'Text', 'spec' => 'Unique Internal System Name Value',
        ]);
        Sanctum::actingAs(new SuperAdmin);

        $first = $this->postJson("/api/super-admin/excel/imports/{$import->id}/rows", ['name' => 'First'])->assertCreated();
        $second = $this->postJson("/api/super-admin/excel/imports/{$import->id}/rows", ['name' => 'Second'])->assertCreated();

        $this->assertTrue(Str::isUuid($first->json('data.excel_id')));
        $this->assertNotSame($first->json('data.excel_id'), $second->json('data.excel_id'));
        $this->assertDatabaseHas('business', ['excel_id' => $first->json('data.excel_id'), 'name' => 'First']);
    }

    #[TestWith(['Reference', null, true])]
    #[TestWith(['Text', "[City].[Name] WHERE [City].[Group Or Transaction]='T'", true])]
    #[TestWith(['Text', '50', false])]
    #[TestWith(['Integer', null, false])]
    public function test_config_responses_include_reference_flag(string $type, ?string $spec, bool $reference): void
    {
        $import = $this->createImport();
        $import->configs()->where('unique_field_name', 'Name')->update([
            'data_type' => $type, 'spec' => $spec, 'on_screen' => 'Visible',
        ]);
        Sanctum::actingAs(new SuperAdmin);

        $this->getJson('/api/super-admin/excel/imports/config?table_name=business&unique_field_name=Name')
            ->assertOk()->assertJsonPath('data.0.reference', $reference);
        $response = $this->getJson("/api/super-admin/excel/imports/{$import->id}")->assertOk();

        $config = collect($response->json('data.configs'))->firstWhere('unique_field_name', 'Name');
        $this->assertSame($reference, $config['reference']);
    }

    public function test_row_writes_require_authentication(): void
    {
        $this->postJson('/api/super-admin/excel/imports/1/rows', ['name' => 'Business'])->assertUnauthorized();
        $this->patchJson('/api/super-admin/excel/imports/1/rows/1', ['name' => 'Business'])->assertUnauthorized();
    }
}
