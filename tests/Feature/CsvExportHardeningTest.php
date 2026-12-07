<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Customer;
use App\Models\User;
use App\Services\ExportService;
use App\Support\Csv;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CsvExportHardeningTest extends TestCase
{
    public function test_formula_cells_are_neutralised(): void
    {
        $this->assertSame("'=1+1", Csv::sanitizeCell('=1+1'));
        $this->assertSame("'+SUM(A1)", Csv::sanitizeCell('+SUM(A1)'));
        $this->assertSame("'-2+3", Csv::sanitizeCell('-2+3'));
        $this->assertSame("'@cmd", Csv::sanitizeCell('@cmd'));
        $this->assertSame("'\tcmd", Csv::sanitizeCell("\tcmd"));
        $this->assertSame("'\rcmd", Csv::sanitizeCell("\rcmd"));
        $this->assertSame('plain text', Csv::sanitizeCell('plain text'));
        $this->assertSame(42, Csv::sanitizeCell(42));
        $this->assertSame('', Csv::sanitizeCell(''));
        $this->assertStringContainsString('"\'=1+1"', Csv::line(['=1+1']));
    }

    public function test_customer_export_neutralises_formula_injection(): void
    {
        Storage::fake('local');

        $company = Company::create([
            'name' => 'CSV Export Co', 'is_active' => true, 'currency_code' => 'USD',
        ]);

        $user = User::factory()->create(['company_id' => $company->id]);
        $this->actingAs($user);

        Customer::create([
            'company_id' => $company->id,
            'name' => '=HYPERLINK("http://evil.example","click")',
            'customer_code' => 'C-001',
            'status' => 'active',
        ]);

        $service = app(ExportService::class);
        $export = $service->generate($service->createRequest($user, 'customers', 'security test'));

        $this->assertSame('ready', $export->status);

        $csv = Storage::disk('local')->get((string) $export->storage_path);

        $this->assertStringContainsString("\"'=HYPERLINK", $csv);
        $this->assertStringContainsString('C-001', $csv);
    }
}
