<?php

namespace Modules\Accounting\Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Modules\Accounting\Models\Taxes\Tax;
use Modules\Users\Models\Company;
use Tests\TestCase;

class TaxApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_input_vat_requires_explicit_designation_and_a_consistent_label_and_percentage(): void
    {
        [$company, $headers] = $this->actingAsCompanyOwner();
        $this->withHeaders($headers);
        $values = ['name' => 'VAT 12%', 'rate' => '12.00', 'status' => 'active'];
        $this->postJson('/api/v1/taxes', $values)->assertCreated();
        $old = Tax::sole();
        $this->assertFalse($old->journal_input_vat);
        $this->getJson('/api/v1/taxes?is_paginated=0')->assertOk()->assertJsonPath('data.0.journalInputVat', false);
        foreach (['Withholding Tax', 'Income Tax', 'Output VAT', 'VAT 8%', '12%', 'Non-VAT'] as $label) {
            $this->postJson('/api/v1/taxes', ['journalInputVat' => true, 'name' => $label] + $values)
                ->assertUnprocessable()->assertJsonValidationErrors('journalInputVat');
        }
        $this->postJson('/api/v1/taxes', ['journalInputVat' => '1'] + $values)->assertUnprocessable();
        $dedicated = ['journalInputVat' => true, 'name' => 'Recoverable Input VAT 12%'] + $values;
        $this->postJson('/api/v1/taxes', $dedicated)->assertCreated();
        $input = Tax::where('journal_input_vat', true)->sole();
        $this->assertSame($company->id, $input->company_id);
        $this->getJson('/api/v1/taxes?search=Recoverable')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.journalInputVat', true);
        $this->patchJson("/api/v1/taxes/{$input->id}", ['rate' => 8] + $dedicated)
            ->assertUnprocessable()->assertJsonValidationErrors('journalInputVat');
        $this->patchJson("/api/v1/taxes/{$input->id}", $values)->assertUnprocessable()->assertJsonValidationErrors('journalInputVat');
        $input->forceFill(['is_used' => true])->save();
        $this->patchJson("/api/v1/taxes/{$input->id}", ['name' => 'VAT', 'journalInputVat' => false] + $values)->assertCreated();
        $this->assertSoftDeleted($input);
        $this->assertTrue($input->refresh()->journal_input_vat);
        $this->assertSame(2, Tax::where('journal_input_vat', false)->count());
        $this->assertSame(3, DB::table('audit_logs')->where('tenant_id', $company->id)->where('action', 'like', 'tax.%')->count());
        $this->expectExceptionMessage('Retain the original input VAT designation');
        (require base_path('Modules/Accounting/database/migrations/2026_12_26_000051_designate_manual_input_vat_rates.php'))->down();
    }

    public function test_company_owner_can_update_tax_inside_current_company_context(): void
    {
        [$company, $headers] = $this->actingAsCompanyOwner();

        $tax = Tax::query()->create([
            'company_id' => $company->getKey(),
            'name' => 'VAT',
            'rate' => 12,
            'status' => 'active',
            'is_used' => false,
        ]);

        $this->withHeaders($headers)
            ->patchJson("/api/v1/taxes/{$tax->getKey()}", [
                'name' => 'Output VAT',
                'rate' => 12,
                'status' => 'inactive',
            ])
            ->assertOk()
            ->assertJsonPath('data.message', 'Tax "Output VAT" updated successfully.');

        $this->assertDatabaseHas('taxes', [
            'id' => (string) $tax->getKey(),
            'name' => 'Output VAT',
            'status' => 'inactive',
        ]);
    }

    public function test_company_owner_can_delete_tax_inside_current_company_context(): void
    {
        [$company, $headers] = $this->actingAsCompanyOwner();

        $tax = Tax::query()->create([
            'company_id' => $company->getKey(),
            'name' => 'Sales Tax',
            'rate' => 10,
            'status' => 'active',
            'is_used' => false,
        ]);

        $this->withHeaders($headers)
            ->deleteJson("/api/v1/taxes/{$tax->getKey()}")
            ->assertOk()
            ->assertJsonPath('message', 'Tax deleted successfully');

        $this->assertDatabaseMissing('taxes', [
            'id' => (string) $tax->getKey(),
        ]);
    }

    public function test_archived_source_link_prevents_hard_deletion_without_a_journal_row(): void
    {
        [$company, $headers] = $this->actingAsCompanyOwner();
        $tax = Tax::create(['company_id' => $company->id, 'name' => 'Legacy tax', 'rate' => '0.01', 'status' => 'active']);
        Schema::create('sales_invoice_lines', function (Blueprint $table) {
            $table->uuid('company_id');
            $table->uuid('tax_id');
        });
        DB::table('sales_invoice_lines')->insert(['company_id' => $company->id, 'tax_id' => $tax->id]);
        $this->withHeaders($headers)->deleteJson("/api/v1/taxes/{$tax->id}")->assertOk();
        $this->assertSoftDeleted($tax);
        $this->assertDatabaseHas('sales_invoice_lines', ['company_id' => $company->id, 'tax_id' => $tax->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'tax.deleted', 'tenant_id' => $company->id, 'auditable_id' => $tax->id]);
    }

    /**
     * @return array{0: Company, 1: array<string, string>}
     */
    private function actingAsCompanyOwner(): array
    {
        $user = User::factory()->create();

        Sanctum::actingAs($user, [], 'sanctum');

        $company = Company::create([
            'name' => 'Tax Test Company '.$user->id,
            'slug' => 'tax-test-company-'.$user->id,
            'status' => 'active',
            'timezone' => 'UTC',
            'owner_user_id' => $user->getKey(),
        ]);

        $user->forceFill(['company_id' => $company->getKey()])->save();

        return [
            $company,
            [
                'X-Company-ID' => (string) $company->getKey(),
            ],
        ];
    }
}
